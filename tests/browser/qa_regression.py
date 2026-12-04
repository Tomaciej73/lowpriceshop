"""Regresja poprawek QA. Konto przez env, rekordy testowe i adres przez CLI.

Testy nie wysyłają poczty i nie zapisują zmian produktu. HTTP jest dozwolone
wyłącznie dla lokalnej instancji testowej. Zrzuty maskują pola prywatne.
"""
from __future__ import annotations

import argparse
import asyncio
import ipaddress
import os
from pathlib import Path
import re
from urllib.parse import urlsplit

from playwright.async_api import async_playwright
from qa_audit import login
from qa_core import Evidence, Human, field, inspect_page, wait_ui


def arguments():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base-url', required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--axe-script', type=Path)
    parser.add_argument('--panel-path', default='panel')
    parser.add_argument('--product-id', type=int)
    parser.add_argument('--expected-offer-url')
    parser.add_argument('--stub-offer-popup', action='store_true', help='Użyj atrapy strony oferty wyłącznie do testu nowej karty.')
    parser.add_argument('--headed', action='store_true')
    parser.add_argument('--color-scheme', choices=['light', 'dark', 'no-preference'], default='light')
    parser.add_argument('--focus-product', action='store_true', help='Powtórz tylko logowanie, edycję i szczegóły wskazanego produktu.')
    parser.add_argument('--devices', nargs='+', choices=['desktop', 'mobile'], default=['desktop', 'mobile'])
    args = parser.parse_args()
    parsed = urlsplit(args.base_url)
    try:
        loopback = ipaddress.ip_address(parsed.hostname or '').is_loopback
    except ValueError:
        loopback = parsed.hostname == 'localhost'
    if parsed.scheme != 'https' and not (parsed.scheme == 'http' and loopback):
        parser.error('Dla zdalnego serwera wymagany jest HTTPS.')
    args.base_url = args.base_url.rstrip('/')
    return args


async def run_device(browser, args, evidence, device):
    viewport = {'width': 1920, 'height': 1080} if device == 'desktop' else {'width': 390, 'height': 844}
    agent = ('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/'
        if device == 'desktop' else 'Mozilla/5.0 (Linux; Android 14; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/')
    agent += browser.version + (' Safari/537.36' if device == 'desktop' else ' Mobile Safari/537.36')
    context = await browser.new_context(viewport=viewport, locale='pl-PL', color_scheme=args.color_scheme, user_agent=agent,
        is_mobile=device == 'mobile', has_touch=device == 'mobile',
        record_video_dir=str(args.output / 'video'), record_video_size=viewport)
    page = await context.new_page()
    evidence.observe(page, device)
    human = Human(page, .5, 2.5)
    panel = args.base_url + '/' + args.panel_path.strip('/')
    try:
        if not args.focus_product:
            await public_checks(page, human, args, evidence, device, panel)

        if not await login(page, human, args, evidence, device):
            return
        async with evidence.case(page, device, 'Telefon: menu domyślnie zamknięte'):
            if device == 'mobile':
                assert not await page.locator('.fi-sidebar-close-overlay').is_visible(), 'Menu zasłania stronę po logowaniu.'
        if args.color_scheme == 'dark':
            async with evidence.case(page, device, 'Motyw systemowy: ciemny interfejs') as case:
                case['html_class'] = await page.locator('html').get_attribute('class')
                assert 'dark' in (case['html_class'] or '').split(), 'Interfejs nie stosuje ciemnego motywu systemowego.'

        for path in (() if args.focus_product else ('', 'products', 'products/create', 'stores', 'stores/create', 'product-sources/create', 'users', 'log-messages', 'status', 'app-settings-page')):
            async with evidence.case(page, device, 'Panel i dostępność: ' + (path or 'dashboard')) as case:
                response = await page.goto(panel + ('/' + path if path else ''), wait_until='load')
                await wait_ui(page)
                assert response.status == 200, str(response.status)
                data = await inspect_page(page, evidence, device, path.replace('/', '-') or 'dashboard', args.axe_script)
                case['overflow'] = data['documentWidth'] - data['viewport']
                case['axe_rules'] = [v['id'] for v in data.get('axe', {}).get('violations', [])]
                assert case['overflow'] <= 2
                if path == 'status':
                    assert not re.search(r'\b(Features Enabled|NOT PUBLISHED|Panel Components)\b', data['body'])
                if path == 'products/create' and device == 'mobile':
                    case['visible_footer_actions'] = await page.locator('form#form > .fi-form-actions:visible').count()
                    case['visible_bar_submit'] = await page.locator('.pb-phone-only[type="submit"]:visible').count()
                    assert case['visible_footer_actions'] == 0 and case['visible_bar_submit'] == 1
                if path == 'app-settings-page':
                    case['remove_sizes'] = await page.locator('.choices__button:visible').evaluate_all('(items)=>items.map(e=>({width:e.getBoundingClientRect().width,height:e.getBoundingClientRect().height}))')
                    assert all(min(item.values()) >= 24 for item in case['remove_sizes'])

        if args.product_id:
            await product_checks(page, context, human, args, evidence, device, panel)
    finally:
        await context.close()
        evidence.flush()


async def public_checks(page, human, args, evidence, device, panel):
    async with evidence.case(page, device, 'Strona główna: kontrast, logo i linki') as case:
        response = await page.goto(args.base_url, wait_until='load')
        assert response.status == 200
        data = await inspect_page(page, evidence, device, 'home', args.axe_script)
        assert not [v for v in data.get('axe', {}).get('violations', []) if v['id'] in ('color-contrast', 'label-content-name-mismatch')]

    async with evidence.case(page, device, 'Rejestracja: profesjonalne komunikaty walidacji, bez wysyłki') as case:
        await page.goto(panel + '/register', wait_until='load')
        await wait_ui(page)
        for name, value in {'name': '[TEST QA] Walidacja', 'email': 'validation@qa.example.test', 'phone': 'abc!', 'password': 'short', 'passwordConfirmation': 'different'}.items():
            await human.type(field(page, name), value, delay=35)
        await human.click(page.locator('form button[type="submit"]').first)
        await wait_ui(page)
        await page.locator('.fi-fo-field-wrp-error-message').first.wait_for(state='visible', timeout=20000)
        case['errors'] = await page.locator('.fi-fo-field-wrp-error-message').all_text_contents()
        case['screenshot'] = await evidence.screenshot(page, device + '-validation')
        assert any('nieprawidłowy format' in error for error in case['errors'])
        assert any('Hasła muszą być takie same.' in error for error in case['errors'])
        assert not any('Format telefon' in error for error in case['errors'])

async def product_checks(page, context, human, args, evidence, device, panel):
    async with evidence.case(page, device, 'Ctrl+A: zaznaczenie tytułu bez otwierania okna') as case:
        await page.goto(panel + f'/products/{args.product_id}/edit', wait_until='load')
        await wait_ui(page)
        await human.click(field(page, 'title'))
        await field(page, 'title').press('Control+A')
        await human.pause()
        case['selection'] = await field(page, 'title').evaluate('e=>({start:e.selectionStart,end:e.selectionEnd,length:e.value.length})')
        case['unexpected_modals'] = await page.locator('.fi-modal-window:visible').count()
        case['screenshot'] = await evidence.screenshot(page, device + '-ctrl-a')
        assert case['unexpected_modals'] == 0
        assert case['selection'] == {'start': 0, 'end': case['selection']['length'], 'length': case['selection']['length']}

    async with evidence.case(page, device, 'PL/EN: zmiana języka zachowuje niezapisany tytuł') as case:
        expected = '[TEST QA] Niezapisany tytuł'
        await human.type(field(page, 'title'), expected)
        await page.evaluate('window.__qaDocumentMarker="retained"')
        await human.click(page.get_by_role('button', name='EN', exact=True))
        await wait_ui(page)
        case['screenshot'] = await evidence.screenshot(page, device + '-english')
        assert await field(page, 'title').input_value() == expected
        assert await page.evaluate('window.__qaDocumentMarker === "retained"')
        await human.click(page.get_by_role('button', name='PL', exact=True))
        await wait_ui(page)

    await page.goto(panel + f'/products/{args.product_id}', wait_until='load')
    await wait_ui(page)
    for name in ('Analiza cen', 'Historia cen', 'Znajdź więcej sklepów'):
        async with evidence.case(page, device, 'Produkt: ' + name) as case:
            if name == 'Znajdź więcej sklepów':
                await human.click(page.get_by_role('tab', name='Przegląd', exact=True))
                await human.click(page.get_by_role('button', name=name, exact=True).first)
                await wait_ui(page)
            tab = page.get_by_role('tab', name=re.compile('^' + re.escape(name)))
            assert await tab.count(), 'Nie znaleziono zakładki.'
            await human.click(tab.first)
            await wait_ui(page)
            data = await inspect_page(page, evidence, device, 'product-' + name, args.axe_script)
            case['body'] = data['body']
            if name == 'Znajdź więcej sklepów' and args.expected_offer_url:
                links = page.locator('a[href="' + args.expected_offer_url + '"]')
                case['offer_links'] = await links.evaluate_all('(items)=>items.map(e=>({target:e.target,rel:e.rel,text:e.textContent}))')
                assert len(case['offer_links']) == 2, 'Wynik nie ma dwóch linków do sprawdzonej oferty.'
                assert all(link['target'] == '_blank' and 'noopener' in link['rel'] for link in case['offer_links'])
                assert await page.locator('a[href*="ceneo.pl"], a[href*="facebook.com"], a[href$="/p/unavailable"], a[href$="/p/wrong-model"]').count() == 0
                if args.stub_offer_popup:
                    # This checks tab behavior, not the retailer's live HTTP availability.
                    await context.route(args.expected_offer_url, lambda route: route.fulfill(status=200, body='<h1>Oferta testowa</h1>', content_type='text/html'))
                async with page.expect_popup() as popup_info:
                    await human.click(links.first)
                popup = await popup_info.value
                await popup.wait_for_load_state()
                assert page.url.startswith(panel), 'Kliknięcie zastąpiło stronę Cenowca.'
                await popup.close()
async def main():
    args = arguments()
    secrets = [os.environ.get('QA_LOGIN_EMAIL', ''), os.environ.get('QA_LOGIN_PASSWORD', '')]
    evidence = Evidence(args.output, secrets)
    async with async_playwright() as playwright:
        browser = await playwright.chromium.launch(headless=not args.headed)
        try:
            for device in args.devices:
                await run_device(browser, args, evidence, device)
        finally:
            await browser.close()
    evidence.flush()
    return evidence.exit_code()


if __name__ == '__main__':
    raise SystemExit(asyncio.run(main()))
