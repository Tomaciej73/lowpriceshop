"""Audyt Cenowca przez publiczny interfejs. Konfiguracja pochodzi z CLI i env.

Hasła nie trafiają do plików. Tryb CRUD wymaga jawnego --exercise-crud.
Nie zapisujemy HAR, trace ani storage_state zawierających hasła i cookies.
"""
from __future__ import annotations

import argparse
import asyncio
from datetime import datetime, timezone
import json
import os
from pathlib import Path
import re
from urllib.parse import urlsplit

from playwright.async_api import async_playwright

from qa_core import Evidence, Human, close_mobile_sidebar, field, inspect_page, wait_ui
from qa_scenarios import business_checks, admin_checks


def arguments():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--base-url', required=True)
    p.add_argument('--panel-path', default='panel')
    p.add_argument('--output', type=Path, required=True)
    p.add_argument('--axe-script', type=Path)
    p.add_argument('--headed', action='store_true')
    p.add_argument('--min-delay', type=float, default=.5)
    p.add_argument('--max-delay', type=float, default=2.5)
    p.add_argument('--devices', nargs='+', choices=['desktop', 'mobile'], default=['desktop', 'mobile'])
    p.add_argument('--exercise-crud', action='store_true')
    p.add_argument('--store-fixture', type=Path)
    p.add_argument('--product-url')
    p.add_argument('--search-query')
    p.add_argument('--skip-public', action='store_true')
    p.add_argument('--skip-crawl', action='store_true')
    args = p.parse_args()
    args.base_url = args.base_url.rstrip('/')
    if urlsplit(args.base_url).scheme != 'https':
        p.error('Audyt konta wymaga adresu HTTPS.')
    if args.min_delay < .5 or args.max_delay < args.min_delay:
        p.error('Opóźnienia muszą mieć zakres od co najmniej 0.5 sekundy.')
    if args.exercise_crud and not (args.store_fixture and args.product_url):
        p.error('CRUD wymaga --store-fixture i --product-url (środowisko demonstracyjne).')
    return args


async def set_polish(page, human):
    button = page.get_by_role('button', name='PL', exact=True)
    if await button.count() and await button.is_visible():
        await human.click(button)
        await wait_ui(page)


async def navigate(page, url, evidence, device, label, axe, a11y=True):
    response = await page.goto(url, wait_until='load', timeout=45000)
    await wait_ui(page)
    await close_mobile_sidebar(page)
    data = await inspect_page(page, evidence, device, label, axe, a11y=a11y)
    data['status'] = response.status if response else None
    # Tylko nagłówki publiczne, bez Set-Cookie i tokenów.
    allowed = ['strict-transport-security', 'content-security-policy', 'x-frame-options', 'x-content-type-options', 'referrer-policy', 'permissions-policy', 'server', 'content-type', 'cache-control']
    data['headers'] = {key: value for key, value in (await response.all_headers()).items() if key in allowed} if response else {}
    evidence.pages[-1].update(status=data['status'], headers=data['headers'])
    evidence.flush()
    assert data['status'] == 200, f"Dokument {label}: HTTP {data['status']}"
    return data


async def public_checks(page, human, args, evidence, device):
    panel = args.base_url + '/' + args.panel_path.strip('/')
    async with evidence.case(page, device, 'Strona główna, zasoby i układ') as case:
        data = await navigate(page, args.base_url, evidence, device, 'home', args.axe_script)
        await human.scroll_page()
        case['cookie_banner'] = await page.locator('[role="dialog"]').filter(has_text=re.compile('cookie|ciastecz|zgod', re.I)).count()
        case['empty_anchors'] = [item for item in data['links'] if item['href'] in ('', '#')]
        case['anchor_targets'] = await page.evaluate('''() => [...document.querySelectorAll('a[href^="#"]')].map(a=>({href:a.getAttribute('href'),target:!!document.getElementById(a.hash.slice(1))}))''')
        assert data['documentWidth'] <= data['viewport'] + 2, 'Strona główna ma przewijanie poziome.'
        assert all(image['loaded'] for image in data['images']), 'Widoczny obraz nie został wczytany.'

    for suffix in ('login', 'register', 'forgot-password'):
        async with evidence.case(page, device, f'Formularz {suffix}: wczytanie i wymagane pola') as case:
            data = await navigate(page, panel + '/' + suffix, evidence, device, suffix, args.axe_script)
            await set_polish(page, human)
            submit = page.locator('form button[type="submit"]').first
            await human.click(submit)
            await wait_ui(page)
            case['invalid_fields'] = await page.locator('form').first.evaluate('''f => [...f.querySelectorAll('input')].filter(e=>!e.checkValidity()).map(e=>({id:e.id,reason:e.validationMessage}))''')
            case['error_text'] = await page.locator('.fi-fo-field-wrp-error-message').all_text_contents()
            case['screenshot'] = await evidence.screenshot(page, device + '-' + suffix + '-required')
            assert case['invalid_fields'] or case['error_text'], 'Pusty formularz nie pokazuje błędu wymaganych danych.'

        async with evidence.case(page, device, f'Formularz {suffix}: błędny format e-maila') as case:
            await human.type(field(page, 'email'), 'niepoprawny-adres')
            await human.click(submit)
            case['email_validity'] = await field(page, 'email').evaluate('e=>({valid:e.checkValidity(),message:e.validationMessage,type:e.type})')
            assert not case['email_validity']['valid'], 'Niepoprawny e-mail przechodzi walidację HTML.'
            case['screenshot'] = await evidence.screenshot(page, device + '-' + suffix + '-email')

    async with evidence.case(page, device, 'PL/EN w formularzu: zachowanie danych i dokumentu') as case:
        await page.goto(panel + '/login', wait_until='load')
        await wait_ui(page)
        await set_polish(page, human)
        address = f"qa+{args.run_id}@example.invalid"
        await human.type(field(page, 'email'), address)
        await page.evaluate('window.__qaDocumentMarker="retained"')
        await human.click(page.get_by_role('button', name='EN', exact=True))
        await wait_ui(page)
        case['heading_en'] = await page.locator('h1').inner_text()
        case['document_retained'] = await page.evaluate('window.__qaDocumentMarker === "retained"')
        case['field_retained'] = await field(page, 'email').input_value() == address
        case['lang'] = await page.locator('html').get_attribute('lang')
        case['screenshot'] = await evidence.screenshot(page, device + '-login-en')
        assert case['document_retained'] and case['field_retained'], 'Zmiana języka przeładowała dokument lub usunęła dane formularza.'
        assert re.search(r'sign in|log in', case['heading_en'], re.I), 'Nagłówek logowania nie został przetłumaczony.'
        await set_polish(page, human)

    if device == 'desktop':
        async with evidence.case(page, device, 'Rejestracja: dane poprawne, XSS, hasło i telefon (bez wysyłki)') as case:
            await page.goto(panel + '/register', wait_until='load')
            await wait_ui(page)
            payload = '<img src=x onerror="window.__qaXss=1">'
            await human.type(field(page, 'name'), payload)
            await human.type(field(page, 'email'), f'qa+{args.run_id}@example.invalid')
            await human.type(field(page, 'phone'), 'abc!')
            await human.type(field(page, 'password'), 'short')
            await human.type(field(page, 'passwordConfirmation'), 'different')
            await human.click(page.locator('form button[type="submit"]').first)
            await wait_ui(page)
            case['errors'] = await page.locator('.fi-fo-field-wrp-error-message').all_text_contents()
            case['xss_executed'] = await page.evaluate('window.__qaXss === 1')
            case['screenshot'] = await evidence.screenshot(page, device + '-register-invalid')
            assert not case['xss_executed'], 'Wykonano kod HTML z pola nazwy.'
            assert case['errors'], 'Brak komunikatów serwera dla błędnego telefonu/hasła.'
            await human.type(field(page, 'name'), '[TEST QA] Rejestracja')
            await human.type(field(page, 'full_name'), 'Tester Audytu')
            await human.type(field(page, 'phone'), '')
            # Losowe hasło wyłącznie w pamięci, formularz nie jest wysyłany.
            test_password = os.urandom(18).hex() + '!'
            evidence.secrets.append(test_password)
            await human.type(field(page, 'password'), test_password)
            await human.type(field(page, 'passwordConfirmation'), test_password)
            case['valid_before_submission'] = await page.locator('form').first.evaluate('f=>f.checkValidity()')
            case['final_submission'] = 'Nie wykonano: produkcja, bez nowego konta i wiadomości.'
            assert case['valid_before_submission'], 'Prawidłowo uzupełniony formularz nadal jest niepoprawny według HTML.'

    async with evidence.case(page, device, 'Niepoprawne logowanie: czytelny błąd bez sesji') as case:
        await page.goto(panel + '/login', wait_until='load')
        await wait_ui(page)
        await human.type(field(page, 'email'), f'qa+{args.run_id}@example.invalid')
        await human.type(field(page, 'password'), os.urandom(12).hex())
        await human.click(page.get_by_role('button', name='Zaloguj się', exact=True))
        await page.locator('.fi-fo-field-wrp-error-message:visible, .fi-no-notification:visible').first.wait_for(timeout=30000)
        await wait_ui(page)
        case['errors'] = await page.locator('.fi-fo-field-wrp-error-message').all_text_contents()
        case['toasts'] = await page.locator('.fi-no-notification:visible').all_text_contents()
        case['screenshot'] = await evidence.screenshot(page, device + '-login-rejected')
        assert page.url.rstrip('/').endswith('/login') and (case['errors'] or case['toasts']), 'Brak czytelnej odmowy błędnego logowania.'


async def login(page, human, args, evidence, device):
    email, password = os.environ.get('QA_LOGIN_EMAIL'), os.environ.get('QA_LOGIN_PASSWORD')
    if not email or not password:
        evidence.notes.append('Pominięto panel: brak QA_LOGIN_EMAIL lub QA_LOGIN_PASSWORD.')
        return False
    async with evidence.case(page, device, 'Logowanie poprawnym kontem testowym') as case:
        await page.goto(args.base_url + '/' + args.panel_path.strip('/') + '/login', wait_until='load')
        await wait_ui(page)
        await set_polish(page, human)
        await human.type(field(page, 'email'), email, delay=35)
        await human.type(field(page, 'password'), password, delay=35)
        await human.click(page.get_by_role('button', name='Zaloguj się', exact=True))
        panel_url = args.base_url + '/' + args.panel_path.strip('/')
        await page.wait_for_url(lambda value: value.startswith(panel_url) and not re.search(r'/(login|register|forgot-password|verify-email)(?:[/?#]|$)', value), timeout=30000)
        await wait_ui(page)
        case['cookies'] = [{k: cookie.get(k) for k in ('name', 'secure', 'httpOnly', 'sameSite')} for cookie in await page.context.cookies()]
        case['screenshot'] = await evidence.screenshot(page, device + '-authenticated')
        return True
    return False


async def crawl(page, human, args, evidence, device):
    paths = ['', 'products', 'products/create', 'tags', 'tags/create', 'stores', 'stores/create', 'product-sources', 'product-sources/create', 'app-settings-page', 'users', 'users/create', 'log-messages', 'status', 'notification-histories', 'api-keys']
    if device == 'mobile':
        paths = ['', 'products', 'products/create', 'tags', 'stores', 'product-sources/create', 'app-settings-page', 'users', 'log-messages', 'status']
    prefix = args.base_url + '/' + args.panel_path.strip('/')
    for path in paths:
        label = 'panel-' + (path.replace('/', '-') or 'dashboard')
        async with evidence.case(page, device, f'Panel: {path or "dashboard"}, HTTP i układ') as case:
            data = await navigate(page, prefix + ('/' + path if path else ''), evidence, device, label, args.axe_script)
            await human.pause()
            case['overflow_width'] = data['documentWidth'] - data['viewport']
            case['missing_images'] = [item for item in data['images'] if not item['loaded']]
            assert case['overflow_width'] <= 2, f"Poziome przewijanie całej strony: {case['overflow_width']} px."
            assert not case['missing_images'], 'Nie udało się wczytać obrazu.'


async def video_walkthrough(browser, state, options, args, evidence, device):
    """Film wyłącznie po zalogowaniu, bez formularzy haseł i danych konta."""
    video_options = {**options, 'storage_state': state, 'record_video_dir': str(evidence.directory / 'video'), 'record_video_size': options['viewport']}
    context = await browser.new_context(**video_options)
    page = await context.new_page()
    human = Human(page, args.min_delay, args.max_delay)
    await page.goto(args.base_url + '/' + args.panel_path.strip('/'), wait_until='load')
    await wait_ui(page)
    await human.scroll_page()
    await human.click(page.get_by_role('button', name='EN', exact=True))
    await wait_ui(page)
    await set_polish(page, human)
    await page.goto(args.base_url + '/' + args.panel_path.strip('/') + '/products', wait_until='load')
    await wait_ui(page)
    await human.pause()
    video = page.video
    await context.close()
    if video:
        await video.save_as(str(evidence.directory / f'{device}-walkthrough.webm'))
        await video.delete()


async def run(args):
    args.run_id = datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%SZ')
    evidence = Evidence(args.output.resolve(), [os.environ.get('QA_LOGIN_EMAIL', ''), os.environ.get('QA_LOGIN_PASSWORD', '')])
    evidence.notes.append({'started_utc': args.run_id, 'base_url': args.base_url, 'crud_enabled': args.exercise_crud, 'tooling': 'Python + Playwright Chromium; axe-core only if configured', 'delays_seconds': [args.min_delay, args.max_delay]})
    async with async_playwright() as pw:
        browser = await pw.chromium.launch(headless=not args.headed)
        for device in args.devices:
            mobile = device == 'mobile'
            platform = 'Linux; Android 14; Pixel 8' if mobile else 'Windows NT 10.0; Win64; x64'
            ua = f'Mozilla/5.0 ({platform}) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{browser.version} ' + ('Mobile ' if mobile else '') + 'Safari/537.36'
            options = {'viewport': {'width': 390 if mobile else 1920, 'height': 844 if mobile else 1080}, 'locale': 'pl-PL', 'timezone_id': 'Europe/Warsaw', 'is_mobile': mobile, 'has_touch': mobile, 'device_scale_factor': 1, 'user_agent': ua, 'color_scheme': 'light'}
            context = await browser.new_context(**options)
            async def guard(route):
                if route.request.method not in ('GET', 'HEAD', 'OPTIONS') and not route.request.url.startswith(args.base_url + '/'):
                    evidence.failures.append({'device': device, 'url': evidence.url(route.request.url), 'error': 'QA guard: zablokowano zapis poza podanym origin HTTPS.'})
                    await route.abort()
                else:
                    await route.continue_()
            await context.route('**/*', guard)
            page = await context.new_page()
            page.set_default_timeout(12000)
            evidence.observe(page, device)
            human = Human(page, args.min_delay, args.max_delay)
            if not args.skip_public:
                await public_checks(page, human, args, evidence, device)
            if await login(page, human, args, evidence, device):
                if not args.skip_crawl:
                    await crawl(page, human, args, evidence, device)
                await admin_checks(page, human, args, evidence, device)
                if device == 'desktop':
                    await business_checks(page, human, args, evidence, device)
                state = await context.storage_state()  # Wyłącznie w pamięci procesu.
                async with evidence.case(page, device, 'Nagranie przeglądu panelu PL/EN'):
                    await video_walkthrough(browser, state, options, args, evidence, device)
                async with evidence.case(page, device, 'Wylogowanie i ochrona panelu'):
                    await page.goto(args.base_url + '/' + args.panel_path.strip('/'), wait_until='load')
                    await wait_ui(page)
                    await human.click(page.get_by_role('button', name='Menu użytkownika', exact=True))
                    await human.click(page.get_by_role('button', name='Wyloguj się', exact=True))
                    await wait_ui(page)
                    response = await page.goto(args.base_url + '/' + args.panel_path.strip('/') + '/users', wait_until='load')
                    await wait_ui(page)
                    assert '/login' in page.url, 'Panel użytkowników dostępny po wylogowaniu.'
            await context.close()
            evidence.flush()
        await browser.close()
    print(json.dumps({status: sum(c['status'] == status for c in evidence.cases) for status in ('PASS', 'FAIL', 'BLOCKED')}, ensure_ascii=False))
    return evidence.exit_code()


if __name__ == '__main__':
    raise SystemExit(asyncio.run(run(arguments())))
