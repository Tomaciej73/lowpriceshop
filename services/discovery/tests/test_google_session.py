import asyncio
import os
from unittest.mock import AsyncMock
from types import SimpleNamespace

import pytest
from playwright.async_api import async_playwright

from backend.config import settings, Settings
from backend.google_session import GoogleSessionStore, google_search_ready, google_page_status, has_google_captcha
from backend.scraper import google_shopping as scraper


def state(value='private-session'):
    return {'cookies': [{'name': 'verification', 'value': value, 'domain': '.google.com', 'path': '/'}], 'origins': []}


def test_worker_uses_the_configured_full_browser_and_keeps_the_sandbox(monkeypatch):
    browser = SimpleNamespace(version='fixture-browser')
    engine = SimpleNamespace(launch=AsyncMock(return_value=browser))
    playwright = SimpleNamespace(chromium=engine)
    monkeypatch.setattr('playwright.async_api.async_playwright',
                        lambda: SimpleNamespace(start=AsyncMock(return_value=playwright)))
    monkeypatch.setattr(scraper, '_browser', None)
    monkeypatch.setattr(scraper, '_playwright', None)
    monkeypatch.setattr(scraper, '_browser_lock', asyncio.Lock())
    monkeypatch.setattr(settings, 'BROWSER_CHANNEL', 'chromium')
    monkeypatch.setattr(settings, 'BROWSER_SANDBOX', True)
    assert asyncio.run(scraper._get_browser()) is browser
    options = engine.launch.call_args.kwargs
    assert options['channel'] == 'chromium'
    assert options['headless'] is True
    assert options['chromium_sandbox'] is True
    assert '--no-sandbox' not in options['args']


def test_empty_browser_channel_from_older_env_uses_the_full_chromium_default():
    assert Settings(_env_file=None, BROWSER_CHANNEL='').BROWSER_CHANNEL == 'chromium'


def test_session_keeps_only_google_data_and_private_file_permissions(tmp_path):
    store = GoogleSessionStore(tmp_path)
    data = state()
    data['cookies'].append({'name': 'foreign', 'value': 'unrelated-secret', 'domain': '.example.test', 'path': '/'})
    data['origins'].append({'origin': 'https://example.test', 'localStorage': []})
    path = store.save('PL', 'unchanged-agent', data)
    loaded = store.load('PL')
    assert loaded['user_agent'] == 'unchanged-agent'
    assert loaded['storage_state'] == state()
    assert 'unrelated-secret' not in path.read_text()
    if os.name != 'nt':
        assert path.stat().st_mode & 0o777 == 0o600


def test_corrupt_session_does_not_expose_cookie_data_in_logs(tmp_path, caplog):
    (tmp_path / 'PL.json').write_text('PRIVATE_COOKIE_CONTENT')
    assert GoogleSessionStore(tmp_path).load('PL') is None
    assert 'PRIVATE_COOKIE_CONTENT' not in caplog.text
    assert 'Nie można odczytać' in caplog.text


def test_country_cannot_escape_the_session_directory(tmp_path):
    with pytest.raises(ValueError):
        GoogleSessionStore(tmp_path).save('../other', 'agent', state())
    assert list(tmp_path.iterdir()) == []


@pytest.mark.parametrize('url,html,ready', [
    ('https://www.google.com/search?q=fixture&udm=28', '<html>Results</html>', True),
    ('https://consent.google.com/search', '<html>Privacy choices</html>', False),
    ('https://www.google.com/', '<html>Homepage</html>', False),
    ('https://www.google.com/sorry/index', '<html>Challenge</html>', False),
    ('https://example.test/search', '<html>Not Google</html>', False),
    ('https://www.google.com/search?q=fixture', '<html>Our systems have detected unusual traffic</html>', False),
    ('https://www.google.pl/search?q=fixture&udm=28', '<html>Sponsored Products<script>var endpoint="/recaptcha/";</script></html>', True),
    ('https://www.google.pl/shopping?q=fixture', '<html>Products</html>', True),
    ('https://www.google.pl.attacker.test/search', '<html>Products</html>', False),
])
def test_manual_confirmation_requires_search_results_without_a_challenge(url, html, ready):
    assert google_search_ready(url, html) is ready


def test_recaptcha_resources_and_javascript_strings_are_not_an_active_challenge():
    html = '<html><body>Sponsored Products<script src="/recaptcha/api.js"></script><script>var message="Our systems have detected unusual traffic";</script></body></html>'
    assert not has_google_captcha(html)
    assert has_google_captcha('<html><form id="captcha-form" action="/sorry/index">Confirm</form></html>')


def test_regional_google_cookies_are_preserved_and_lookalike_domains_are_excluded(tmp_path):
    data = state()
    data['cookies'] += [{'name': 'NID', 'value': 'polish-session', 'domain': '.google.pl', 'path': '/'},
                        {'name': 'fake', 'value': 'private', 'domain': '.google.pl.attacker.test', 'path': '/'}]
    store = GoogleSessionStore(tmp_path)
    store.save('PL', 'agent', data)
    cookies = store.load('PL')['storage_state']['cookies']
    assert any(cookie['domain'] == '.google.pl' for cookie in cookies)
    assert all(cookie['name'] != 'fake' for cookie in cookies)


def test_polish_search_uses_the_same_domain_as_the_saved_session():
    worker = scraper.GoogleShoppingScraper()
    assert worker._build_search_url('fixture', worker._get_country_config('PL')).startswith('https://google.pl/search?')


def test_british_session_uses_iso_country_code_instead_of_google_gl_alias():
    config = scraper.GoogleShoppingScraper._get_country_config('GB')
    assert config.gl == 'uk'
    assert config.country_code == 'GB'


def fake_browser(monkeypatch, tmp_path, html):
    monkeypatch.setattr(settings, 'BROWSER_STATE_DIR', str(tmp_path))
    monkeypatch.setattr(scraper, '_session_locks', {})
    page = AsyncMock()
    page.goto.return_value.status = 200
    page.content.return_value = html
    page.url = 'https://www.google.com/search?q=fixture'
    context = AsyncMock()
    context.new_page.return_value = page
    context.storage_state.return_value = state('updated-session')
    browser = AsyncMock()
    browser.new_context.return_value = context
    monkeypatch.setattr(scraper, '_get_browser', AsyncMock(return_value=browser))
    return browser, context, page


def test_worker_reuses_manual_session_and_saves_updated_cookies(tmp_path, monkeypatch):
    store = GoogleSessionStore(tmp_path)
    store.save('PL', 'manual-browser-agent', state())
    browser, context, page = fake_browser(monkeypatch, tmp_path, '<html>Wyniki wyszukiwania</html>')
    worker = scraper.GoogleShoppingScraper()
    asyncio.run(worker._fetch_with_playwright('https://www.google.com/search?q=fixture', worker._get_country_config('PL')))
    assert browser.new_context.call_args.kwargs['user_agent'] == 'manual-browser-agent'
    assert browser.new_context.call_args.kwargs['storage_state'] == state()
    context.add_cookies.assert_not_called()
    assert store.load('PL')['storage_state'] == state('updated-session')
    page.close.assert_awaited_once()
    context.close.assert_awaited_once()


def test_captcha_does_not_overwrite_the_previously_confirmed_session(tmp_path, monkeypatch):
    store = GoogleSessionStore(tmp_path)
    path = store.save('PL', 'manual-agent', state())
    previous = path.read_bytes()
    _, context, page = fake_browser(monkeypatch, tmp_path, '<html>Our systems have detected unusual traffic</html>')
    worker = scraper.GoogleShoppingScraper()
    with pytest.raises(scraper.CaptchaError):
        asyncio.run(worker._fetch_with_playwright('https://www.google.com/search?q=fixture', worker._get_country_config('PL')))
    assert path.read_bytes() == previous
    context.storage_state.assert_not_called()
    page.close.assert_awaited_once()
    context.close.assert_awaited_once()


def test_session_write_failure_keeps_search_results_and_does_not_log_private_data(tmp_path, monkeypatch, caplog):
    GoogleSessionStore(tmp_path).save('PL', 'manual-agent', state())
    fake_browser(monkeypatch, tmp_path, '<html>Wyniki wyszukiwania</html>')

    def denied(*_args, **_kwargs):
        raise OSError('PRIVATE_COOKIE_CONTENT')

    monkeypatch.setattr(GoogleSessionStore, 'save', denied)
    worker = scraper.GoogleShoppingScraper()
    html = asyncio.run(worker._fetch_with_playwright('https://www.google.com/search?q=fixture', worker._get_country_config('PL')))
    assert 'Wyniki wyszukiwania' in html
    assert 'Nie udało się zapisać' in caplog.text
    assert 'PRIVATE_COOKIE_CONTENT' not in caplog.text


def test_privacy_confirmation_is_reported_instead_of_an_empty_success(tmp_path, monkeypatch):
    _, context, page = fake_browser(monkeypatch, tmp_path, '<html>Privacy choices</html>')
    page.url = 'https://consent.google.com/'
    worker = scraper.GoogleShoppingScraper()
    with pytest.raises(scraper.VerificationRequiredError) as error:
        asyncio.run(worker._fetch_with_playwright('https://www.google.com/search?q=fixture', worker._get_country_config('PL')))
    from backend.services.search import SearchService
    assert SearchService.failure_reason(error.value) == 'verification_required'
    assert not (tmp_path / 'PL.json').exists()
    context.close.assert_awaited_once()


def test_requests_for_one_country_do_not_race_session_updates(monkeypatch):
    monkeypatch.setattr(scraper, '_session_locks', {})
    active = maximum = 0

    async def fetch(*_args):
        nonlocal active, maximum
        active += 1
        maximum = max(maximum, active)
        await asyncio.sleep(.01)
        active -= 1
        return 'ok'

    worker = scraper.GoogleShoppingScraper()
    monkeypatch.setattr(worker, '_fetch_in_session', fetch)

    async def requests():
        return await asyncio.gather(*(worker._fetch_with_playwright('fixture', worker._get_country_config('PL')) for _ in range(3)))

    assert asyncio.run(requests()) == ['ok'] * 3
    assert maximum == 1


def test_diagnostics_show_expiration_and_network_metadata_without_private_cookie_data(tmp_path):
    store = GoogleSessionStore(tmp_path)
    data = state('PRIVATE_COOKIE_VALUE')
    data['cookies'][0]['expires'] = 1
    store.save('PL', 'private-agent', data, network_mode='proxy', confirmed=True)
    diagnostic = store.diagnostics('PL')
    assert diagnostic['status'] == 'empty_or_expired'
    assert diagnostic['cookies_count'] == 1
    assert diagnostic['unexpired_cookies_count'] == 0
    assert diagnostic['network_mode'] == 'proxy'
    assert diagnostic['confirmed_at']
    assert 'PRIVATE_COOKIE_VALUE' not in str(diagnostic)
    assert 'private-agent' not in str(diagnostic)


def test_worker_updates_keep_operator_confirmation_metadata(tmp_path):
    store = GoogleSessionStore(tmp_path)
    store.save('PL', 'agent', state(), network_mode='proxy', confirmed=True)
    first = store.load('PL')['confirmed_at']
    store.save('PL', 'agent', state('updated'))
    assert store.load('PL')['confirmed_at'] == first
    assert store.load('PL')['network_mode'] == 'proxy'


def test_unconfirmed_browser_uses_its_native_user_agent(tmp_path, monkeypatch):
    browser, context, page = fake_browser(monkeypatch, tmp_path, '<html>Wyniki wyszukiwania</html>')
    page.evaluate.return_value = 'native-Chromium-agent'
    worker = scraper.GoogleShoppingScraper()
    asyncio.run(worker._fetch_with_playwright('https://google.pl/search?q=fixture', worker._get_country_config('PL')))
    assert 'user_agent' not in browser.new_context.call_args.kwargs
    assert GoogleSessionStore(tmp_path).load('PL')['user_agent'] == 'native-Chromium-agent'
    page.add_init_script.assert_not_called()


def test_captcha_cooldown_stops_repeated_google_requests_and_new_session_reenables_attempt(tmp_path, monkeypatch):
    _, context, page = fake_browser(monkeypatch, tmp_path, '<form id="captcha-form" action="/sorry/index">Confirm</form>')
    monkeypatch.setattr(scraper, '_challenge_cooldowns', {})
    monkeypatch.setattr(settings, 'BROWSER_CHALLENGE_COOLDOWN_SECONDS', 900)
    worker = scraper.GoogleShoppingScraper()
    config = worker._get_country_config('PL')
    with pytest.raises(scraper.CaptchaError):
        asyncio.run(worker._fetch_with_playwright('https://google.pl/search?q=fixture', config))
    count = page.goto.await_count
    with pytest.raises(scraper.CaptchaError):
        asyncio.run(worker._fetch_with_playwright('https://google.pl/search?q=fixture', config))
    assert page.goto.await_count == count
    GoogleSessionStore(tmp_path).save('PL', 'confirmed-agent', state(), network_mode='proxy', confirmed=True)
    page.content.return_value = '<html>Wyniki wyszukiwania</html>'
    assert 'Wyniki' in asyncio.run(worker._fetch_with_playwright('https://google.pl/search?q=fixture', config))
    assert page.goto.await_count > count
    page.add_init_script.assert_not_called()


def test_real_chromium_reuses_cookies_and_local_storage_after_browser_restart(tmp_path):
    async def run():
        store = GoogleSessionStore(tmp_path)
        async with async_playwright() as pw:
            browser = await pw.chromium.launch(channel=settings.BROWSER_CHANNEL, args=['--no-sandbox', '--disable-background-networking'])
            context = await browser.new_context()

            async def fixture(route):
                await route.fulfill(status=200, content_type='text/html', body='<html>Local verification fixture</html>')

            await context.route('**/*', fixture)
            page = await context.new_page()
            await page.goto('https://www.google.com')
            await context.add_cookies([{'name': 'verified-fixture', 'value': 'human-fixture', 'domain': '.google.com', 'path': '/', 'secure': True}])
            await page.evaluate("localStorage.setItem('verification-fixture', 'remembered')")
            ua = await page.evaluate('navigator.userAgent')
            store.save('PL', ua, await context.storage_state(indexed_db=True))
            await browser.close()

            browser = await pw.chromium.launch(channel=settings.BROWSER_CHANNEL, args=['--no-sandbox', '--disable-background-networking'])
            profile = GoogleSessionStore(tmp_path).load('PL')
            context = await browser.new_context(user_agent=profile['user_agent'], storage_state=profile['storage_state'])
            await context.route('**/*', fixture)
            page = await context.new_page()
            await page.goto('https://www.google.com')
            assert any(cookie['name'] == 'verified-fixture' and cookie['value'] == 'human-fixture' for cookie in await context.cookies())
            assert await page.evaluate("localStorage.getItem('verification-fixture')") == 'remembered'
            await browser.close()

    asyncio.run(run())
