import asyncio

from backend.config import settings
from backend.google_session import GoogleSessionStore
from backend.scraper.google_shopping import CaptchaError
from backend.services.search import SearchService


def service(monkeypatch, tmp_path):
    monkeypatch.setattr(settings, 'BROWSER_STATE_DIR', str(tmp_path))
    monkeypatch.setattr(settings, 'BROWSER_CHALLENGE_COOLDOWN_SECONDS', 900)
    worker = SearchService()
    worker._backend = 'playwright'
    return worker


def test_one_captcha_pauses_other_countries_and_later_searches(monkeypatch, tmp_path):
    worker = service(monkeypatch, tmp_path)
    calls = []

    async def blocked(query, country, maximum):
        calls.append(country)
        raise CaptchaError('fixture challenge')

    monkeypatch.setattr(worker, '_search_country', blocked)
    diagnostics = []
    asyncio.run(worker.search('fixture', ['PL', 'DE', 'US'], diagnostics=diagnostics))
    assert calls == ['PL']
    assert [item['status'] for item in diagnostics] == ['captcha', 'captcha_paused', 'captcha_paused']
    asyncio.run(worker.search('another fixture', ['DE', 'US']))
    assert calls == ['PL']
    assert worker.browser_pause_status()['paused']


def test_saved_session_is_probed_first_and_a_refreshed_session_reopens_the_circuit(monkeypatch, tmp_path):
    worker = service(monkeypatch, tmp_path)
    store = GoogleSessionStore(tmp_path)
    state = {'cookies': [], 'origins': []}
    store.save('PL', 'fixture browser', state, confirmed=True)
    calls = []

    async def blocked(query, country, maximum):
        calls.append(country)
        raise CaptchaError('fixture challenge')

    monkeypatch.setattr(worker, '_search_country', blocked)
    asyncio.run(worker.search('fixture', ['US', 'DE', 'PL']))
    assert calls == ['PL']
    store.save('PL', 'fixture browser updated', state, confirmed=True)
    assert not worker.browser_pause_status()['paused']

    async def healthy(query, country, maximum):
        calls.append(country)
        return []

    monkeypatch.setattr(worker, '_search_country', healthy)
    asyncio.run(worker.search('fixture', ['PL', 'DE']))
    assert calls == ['PL', 'PL', 'DE']


def test_an_explicit_country_priority_is_respected(monkeypatch, tmp_path):
    worker = service(monkeypatch, tmp_path)
    GoogleSessionStore(tmp_path).save('PL', 'fixture', {'cookies': [], 'origins': []})
    calls = []

    async def healthy(query, country, maximum):
        calls.append(country)
        return []

    monkeypatch.setattr(worker, '_search_country', healthy)
    asyncio.run(worker.search('fixture', ['PL', 'DE'], primary_country='DE'))
    assert calls[0] == 'DE'


def test_automatic_cookie_refresh_does_not_cancel_a_network_pause(monkeypatch, tmp_path):
    worker = service(monkeypatch, tmp_path)
    store = GoogleSessionStore(tmp_path)
    state = {'cookies': [], 'origins': []}
    store.save('PL', 'fixture browser', state, confirmed=True)
    worker.pause_browser('captcha', 'DE')
    store.save('PL', 'fixture worker update', state)
    assert worker.browser_pause_status()['paused']


def test_browser_pause_does_not_disable_an_api_backend(monkeypatch, tmp_path):
    worker = service(monkeypatch, tmp_path)
    worker.pause_browser('captcha', 'PL')
    worker._backend = 'serper'
    calls = []

    async def healthy(query, country, maximum):
        calls.append(country)
        return []

    monkeypatch.setattr(worker, '_search_country', healthy)
    asyncio.run(worker.search('fixture', ['PL', 'DE']))
    assert set(calls) == {'PL', 'DE'}
