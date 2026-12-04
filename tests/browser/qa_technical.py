"""Uzupełniające testy linków, favicon, logowania i diagnostyki SMTP.

Źródłem adresów linków są artefakty rzeczywistego przeglądu, nie słownik URL.
Sprawdzenie SMTP otwiera połączenie TLS, lecz nie wysyła wiadomości.
"""
import argparse
import asyncio
import json
import os
from pathlib import Path
import re
import time
from urllib.parse import urljoin, urlsplit

from playwright.async_api import async_playwright
from qa_audit import login, set_polish
from qa_core import Evidence, Human, field, wait_ui


async def run(args):
    args.min_delay, args.max_delay = .5, 2.5
    evidence = Evidence(args.output.resolve(), [os.environ.get('QA_LOGIN_EMAIL', ''), os.environ.get('QA_LOGIN_PASSWORD', '')])
    async with async_playwright() as pw:
        browser = await pw.chromium.launch(headless=True)
        context = await browser.new_context(viewport={'width': 1920, 'height': 1080}, locale='pl-PL', timezone_id='Europe/Warsaw')
        page = await context.new_page()
        page.set_default_timeout(12000)
        evidence.observe(page, 'technical')
        human = Human(page, .5, 2.5)
        panel = args.base_url + '/' + args.panel_path.strip('/')

        async with evidence.case(page, 'technical', 'Nawigacja publiczna: rzeczywisty link logowania') as case:
            response = await page.goto(args.base_url, wait_until='load')
            await wait_ui(page)
            case['tls'] = await response.security_details()
            login_link = page.get_by_role('link', name='Zaloguj się', exact=True).first
            case['generated_href'] = await login_link.get_attribute('href')
            await human.click(login_link)
            await wait_ui(page)
            assert page.url.startswith(panel + '/login'), 'Link logowania nie otwiera formularza przez HTTPS.'

        async with evidence.case(page, 'technical', 'Favicon, manifest i ikony') as case:
            icons = await page.locator('link[rel*="icon"],link[rel="manifest"]').evaluate_all('es=>es.map(e=>({rel:e.rel,href:e.href,type:e.type,sizes:e.sizes?.value}))')
            results = []
            for icon in icons:
                target = args.base_url + urlsplit(icon['href']).path if urlsplit(icon['href']).netloc == urlsplit(args.base_url).netloc else icon['href']
                response = await context.request.get(target, timeout=30000)
                body = await response.body()
                item = {'rel': icon['rel'], 'url': evidence.url(target), 'status': response.status, 'mime': response.headers.get('content-type'), 'bytes': len(body), 'ico_header_valid': body[:4] == bytes([0, 0, 1, 0]) if target.endswith('.ico') else None}
                results.append(item)
                assert response.status == 200 and body, 'Brak zasobu ikony/manifestu: ' + evidence.url(target)
                if icon['rel'] == 'manifest':
                    manifest = json.loads(body)
                    item['manifest_name'] = manifest.get('name')
                    item['manifest_icons'] = []
                    for child in manifest.get('icons', []):
                        child_url = urljoin(target, child['src'])
                        child_url = args.base_url + urlsplit(child_url).path
                        child_response = await context.request.get(child_url)
                        item['manifest_icons'].append({'src': evidence.url(child_url), 'status': child_response.status})
                        assert child_response.status == 200, 'Brak ikony wymienionej w manifeście.'
            case['assets'] = results
            assert icons, 'Brak deklaracji ikon w HTML.'

        async with evidence.case(page, 'technical', 'Ochrona podstron bez zalogowania i strona 404') as case:
            checks = []
            for path in ('users', 'log-messages', 'app-settings-page', 'status'):
                response = await context.request.get(panel + '/' + path)
                checks.append({'path': path, 'status': response.status, 'final_url': evidence.url(response.url)})
                assert '/login' in response.url, 'Dostęp gościa do chronionej strony: ' + path
            response = await context.request.get(args.base_url + '/__qa_nonexistent_route__')
            case['not_found_status'] = response.status
            case['protected'] = checks
            assert response.status == 404, 'Nieistniejąca strona nie zwraca HTTP 404.'

        async with evidence.case(page, 'technical', 'Ponowna kontrola błędnego logowania po zakończeniu żądania') as case:
            await page.goto(panel + '/login', wait_until='load')
            await wait_ui(page)
            await set_polish(page, human)
            await human.type(field(page, 'email'), f'qa+{int(time.time())}@example.invalid')
            await human.type(field(page, 'password'), os.urandom(14).hex())
            started = time.monotonic()
            await human.click(page.get_by_role('button', name='Zaloguj się', exact=True))
            await page.locator('.fi-fo-field-wrp-error-message:visible, .fi-no-notification:visible').first.wait_for(timeout=45000)
            case['feedback_seconds'] = round(time.monotonic() - started, 2)
            case['errors'] = await page.locator('.fi-fo-field-wrp-error-message').all_text_contents()
            case['toasts'] = await page.locator('.fi-no-notification:visible').all_text_contents()
            case['screenshot'] = await evidence.screenshot(page, 'technical-login-rejected')
            assert '/login' in page.url and (case['errors'] or case['toasts']), 'Brak odmowy logowania.'
            await page.wait_for_timeout(6000)
            case['toasts_after_6s'] = await page.locator('.fi-no-notification:visible').count()

        if await login(page, human, args, evidence, 'technical'):
            async with evidence.case(page, 'technical', 'Panel: rzeczywiste kliknięcia menu, filtrów i wyszukiwarki') as case:
                await human.click(page.get_by_role('link', name='Produkty', exact=True))
                await wait_ui(page)
                assert page.url.rstrip('/').endswith('/products')
                tab = page.get_by_role('tab').filter(has_text='Warto kupić')
                await human.click(tab.first)
                await wait_ui(page)
                case['active_filter'] = await tab.first.get_attribute('aria-selected')
                search = page.locator('input[type="search"]:visible').first
                await human.type(search, '[TEST QA]')
                await page.wait_for_timeout(2500)
                case['search_screenshot'] = await evidence.screenshot(page, 'technical-global-search')
                case['url_has_query'] = bool(urlsplit(page.url).query)
                await page.keyboard.press('Escape')

            async with evidence.case(page, 'technical', 'Linki wewnętrzne odkryte w trakcie audytu') as case:
                urls = set()
                generated_http = set()
                for source in args.source_results:
                    data = json.loads(source.read_text(encoding='utf-8'))
                    for entry in data.get('pages', []):
                        for link in entry.get('links', []):
                            href = link['href']
                            parsed = urlsplit(href)
                            if parsed.netloc == urlsplit(args.base_url).netloc:
                                if parsed.scheme == 'http':
                                    generated_http.add(parsed.path)
                                if not parsed.query and not re.search(r'logout|delete|destroy', parsed.path):
                                    urls.add(args.base_url + parsed.path)
                checks = []
                for target in sorted(urls):
                    response = await context.request.get(target, timeout=30000)
                    checks.append({'url': evidence.url(target), 'status': response.status, 'final_url': evidence.url(response.url)})
                    await asyncio.sleep(.2)
                case['links'] = checks
                case['http_generated_paths'] = sorted(generated_http)
                case['broken'] = [item for item in checks if item['status'] >= 400]
                assert not case['broken'], 'Znaleziono uszkodzone linki wewnętrzne.'

            async with evidence.case(page, 'technical', 'SMTP/TLS: diagnostyka bez wiadomości i wygaszenie toasta') as case:
                await page.goto(panel + '/app-settings-page', wait_until='load')
                await wait_ui(page)
                await human.click(page.get_by_role('tab', name='Powiadomienia', exact=True))
                await wait_ui(page)
                button = page.get_by_role('button', name='Sprawdź SMTP i TLS', exact=True)
                await human.click(button)
                await page.locator('.fi-no-notification:visible').first.wait_for(timeout=45000)
                case['toast'] = await page.locator('.fi-no-notification:visible').all_text_contents()
                case['screenshot'] = await evidence.screenshot(page, 'technical-smtp-toast')
                await page.wait_for_timeout(6000)
                case['toasts_after_6s'] = await page.locator('.fi-no-notification:visible').count()
                assert case['toasts_after_6s'] == 0, 'Toast SMTP pozostaje widoczny po 6 sekundach.'
        await context.close()
        await browser.close()
    evidence.flush()
    return evidence.exit_code()


if __name__ == '__main__':
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--base-url', required=True)
    p.add_argument('--panel-path', default='panel')
    p.add_argument('--output', type=Path, required=True)
    p.add_argument('--source-results', type=Path, nargs='+', required=True)
    p.add_argument('--axe-script', type=Path)
    args = p.parse_args()
    args.base_url = args.base_url.rstrip('/')
    if not args.base_url.startswith('https://'):
        p.error('Wymagany jest HTTPS.')
    raise SystemExit(asyncio.run(run(args)))
