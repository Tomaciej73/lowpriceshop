"""Monitoring przez UI: URL lub nazwa, kolejka, oferty innych sklepów i PL/EN.

Uruchamiaj na środowisku testowym z atrapami dostawców i aktywnym workerem.
Adres, konto, oczekiwane sklepy i katalog dowodów pochodzą z CLI lub env.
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
from qa_core import Evidence, Human, field, inspect_page, select_native_or_custom, wait_ui


def arguments():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base-url', required=True)
    parser.add_argument('--panel-path', default='panel')
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--axe-script', type=Path)
    parser.add_argument('--product-name', required=True)
    parser.add_argument('--offer-url', help='Opcjonalny link startowy. Bez niego test dodaje produkt po nazwie.')
    parser.add_argument('--expected-hosts', nargs='+', required=True)
    parser.add_argument('--expected-offers', type=int, required=True)
    parser.add_argument('--expected-status', required=True)
    parser.add_argument('--headed', action='store_true')
    parser.add_argument('--devices', nargs='+', choices=['desktop', 'mobile'], default=['desktop', 'mobile'])
    args = parser.parse_args()
    args.base_url = args.base_url.rstrip('/')
    location = urlsplit(args.base_url)
    try:
        local = ipaddress.ip_address(location.hostname or '').is_loopback
    except ValueError:
        local = location.hostname == 'localhost'
    if location.scheme != 'https' and not (location.scheme == 'http' and local):
        parser.error('Dla zdalnego serwera wymagany jest HTTPS.')
    return args


async def device_checks(browser, args, evidence, device):
    viewport = {'width': 1920, 'height': 1080} if device == 'desktop' else {'width': 390, 'height': 844}
    context = await browser.new_context(viewport=viewport, is_mobile=device == 'mobile', has_touch=device == 'mobile',
        locale='pl-PL', color_scheme='dark' if device == 'desktop' else 'light')
    page = await context.new_page()
    evidence.observe(page, device)
    human = Human(page, .5, 2.5)
    panel = args.base_url + '/' + args.panel_path.strip('/')
    try:
        if not await login(page, human, args, evidence, device):
            return
        async with evidence.case(page, device, 'Formularz produktu: link oferty i alternatywna nazwa') as case:
            await page.goto(panel + '/products/create', wait_until='load')
            await wait_ui(page)
            assert await field(page, 'title').is_visible(), 'Brak pola nazwy produktu.'
            assert await field(page, 'url').is_visible(), 'Brak pola linku do oferty.'
            url_box = await field(page, 'url').bounding_box()
            name_box = await field(page, 'title').bounding_box()
            assert url_box['y'] < name_box['y'], 'Link oferty powinien być pierwszą metodą dodawania.'
            assert await field(page, 'url').get_attribute('required') is None, 'URL nadal jest obowiązkowy.'
            assert await page.get_by_role('switch', name='Automatycznie wyszukuj oferty w innych sklepach').get_attribute('aria-checked') == 'true', 'Monitoring nie jest domyślnie aktywny.'
            data = await inspect_page(page, evidence, device, 'create-name-only', args.axe_script)
            assert data['documentWidth'] - data['viewport'] <= 2
            assert not data.get('axe', {}).get('violations', [])
        async with evidence.case(page, device, 'Utworzenie i automatyczne przekierowanie do produktu') as case:
            if args.offer_url:
                await human.type(field(page, 'url'), args.offer_url)
                assert await field(page, 'title').input_value() == '', 'Nazwa powinna zostać odczytana z oferty.'
            else:
                await human.type(field(page, 'title'), args.product_name)
            frequency, label = ('3600', 'Co godzinę') if device == 'desktop' else ('7200', 'Co 2 godziny')
            await select_native_or_custom(page, human, 'refresh_interval', frequency, label)
            await human.click(page.locator('button[type="submit"]:visible').first)
            await page.wait_for_url(re.compile(re.escape(panel) + r'/products/\d+$'), timeout=30000)
            case['product_id'] = int(page.url.rsplit('/', 1)[-1])
            evidence.records.append({'device': device, 'product_id': case['product_id'], 'interval_seconds': int(frequency),
                'entry': 'url' if args.offer_url else 'name'})
            await page.evaluate('window.__qaMonitoringDocument="retained"')
        async with evidence.case(page, device, 'Oferty innych sklepów pojawiają się automatycznie') as case:
            section = page.locator('.fi-section').filter(has=page.get_by_text('Automatyczny monitoring internetu', exact=True)).first
            await section.get_by_text(args.expected_status, exact=True).wait_for(state='visible', timeout=90000)
            await section.get_by_text(f'Zweryfikowane oferty: {args.expected_offers}; nowe śledzone oferty: {args.expected_offers}.', exact=True).wait_for(timeout=20000)
            for host in args.expected_hosts:
                await page.locator('a[href*="' + host + '"]').first.wait_for(state='attached', timeout=20000)
            if args.offer_url:
                source_link = page.locator('a[href="' + args.offer_url + '"]').first
                await source_link.wait_for(state='attached', timeout=20000)
                assert await source_link.get_attribute('target') == '_blank', 'Link oferty powinien otwierać nową kartę.'
            assert await page.evaluate('window.__qaMonitoringDocument === "retained"'), 'Dokument został przeładowany.'
            case['screenshot'] = await evidence.screenshot(page, device + '-automatic-offers')
            case['status'] = 'PASS'
            case['monitoring'] = await section.inner_text()
        async with evidence.case(page, device, 'PL/EN zachowuje produkt i stan dokumentu'):
            await page.evaluate('''() => {
                window.__qaLocaleEvents = [];
                window.addEventListener('ui-locale-updated', event => window.__qaLocaleEvents.push(event.detail.locale));
            }''')
            await human.click(page.get_by_role('button', name='EN', exact=True))
            await page.wait_for_function('window.__qaLocaleEvents.includes("en")', timeout=20000)
            await page.get_by_text('Internet monitoring', exact=True).wait_for(state='visible')
            await page.locator('#pb-where-heading').filter(has_text='Where to buy').wait_for(state='visible')
            assert await page.evaluate('window.__qaMonitoringDocument === "retained"')
            assert await page.locator('h1').inner_text() == args.product_name
            await human.click(page.get_by_role('button', name='PL', exact=True))
            await page.wait_for_function('window.__qaLocaleEvents.includes("pl")', timeout=20000)
            await page.get_by_text('Automatyczny monitoring internetu', exact=True).wait_for(state='visible')
            await page.locator('#pb-where-heading').filter(has_text='Gdzie kupić').wait_for(state='visible', timeout=20000)
            assert not await page.get_by_text('No alerts are set for this product.', exact=True).is_visible()
            await human.click(page.get_by_role('tab', name=re.compile('^Historia cen')))
            await page.get_by_role('heading', name='Wszystkie zapisane ceny', exact=True).wait_for(state='visible')
            assert not await page.get_by_text('Filters apply as you change them.', exact=True).is_visible()
            await human.click(page.get_by_role('tab', name='Przegląd', exact=True))
        async with evidence.case(page, device, 'Monitoring: dostępność i układ na docelowym ekranie'):
            data = await inspect_page(page, evidence, device, 'monitored-product', args.axe_script)
            assert data['documentWidth'] - data['viewport'] <= 2
            assert not data.get('axe', {}).get('violations', [])
            assert not [item for item in data['images'] if not item['loaded']]
        async with evidence.case(page, device, 'Edycja zachowuje wybrany interwał'):
            product_id = page.url.rsplit('/', 1)[-1]
            await page.goto(panel + '/products/' + product_id + '/edit', wait_until='load')
            await wait_ui(page)
            await human.click(page.get_by_role('tab', name='Śledzenie', exact=True))
            assert await field(page, 'refresh_interval').input_value() == frequency
            assert await page.get_by_role('switch', name='Automatycznie wyszukuj oferty w innych sklepach').get_attribute('aria-checked') == 'true'
    finally:
        await context.close()
        evidence.flush()


async def main():
    args = arguments()
    evidence = Evidence(args.output, [os.environ.get('QA_LOGIN_EMAIL', ''), os.environ.get('QA_LOGIN_PASSWORD', '')])
    async with async_playwright() as pw:
        browser = await pw.chromium.launch(headless=not args.headed)
        try:
            for device in args.devices:
                await device_checks(browser, args, evidence, device)
        finally:
            await browser.close()
    return evidence.exit_code()


if __name__ == '__main__':
    raise SystemExit(asyncio.run(main()))
