"""Regresja lokalna: pełne kanoniczne URL-e, poszlaki, warianty i dwa widoki UI.

Wymaga odizolowanego środowiska z atrapami sklepów i jednorazowego konta.
Dane konta są pobierane wyłącznie z QA_LOGIN_EMAIL i QA_LOGIN_PASSWORD.
Scenariusz nie wysyła zapytań do prawdziwych sklepów ani do Google.
"""
from __future__ import annotations

import argparse
import asyncio
import os
from pathlib import Path
from urllib.parse import urlsplit

from playwright.async_api import async_playwright
from qa_audit import login
from qa_core import Evidence, Human, field, inspect_page, wait_ui


async def full_anchor(locator, expected):
    assert (await locator.inner_text()).strip() == expected, 'Widoczny URL został skrócony.'
    assert await locator.get_attribute('href') == expected
    assert await locator.get_attribute('target') == '_blank'
    assert {'noopener', 'noreferrer'} <= set((await locator.get_attribute('rel') or '').split())
    css = await locator.evaluate('e => ({overflow: getComputedStyle(e).textOverflow, wrap: getComputedStyle(e).whiteSpace})')
    assert css['overflow'] != 'ellipsis' and css['wrap'] != 'nowrap', 'CSS nadal obcina tekst linku.'


async def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base-url', required=True)
    parser.add_argument('--panel-path', default='panel')
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--axe-script', type=Path)
    parser.add_argument('--source-url', required=True)
    parser.add_argument('--canonical-url', required=True)
    parser.add_argument('--linked-url', required=True)
    parser.add_argument('--merchant-url', required=True)
    parser.add_argument('--forum-url', required=True)
    parser.add_argument('--comparison-url', required=True)
    parser.add_argument('--blocked-url', required=True)
    parser.add_argument('--unavailable-url', required=True)
    parser.add_argument('--catalogue-url', action='append', default=[])
    parser.add_argument('--rejected-url', action='append', default=[])
    parser.add_argument('--headed', action='store_true')
    args = parser.parse_args()
    if urlsplit(args.base_url).hostname not in ('127.0.0.1', 'localhost'):
        raise SystemExit('Ten scenariusz wymaga lokalnych atrap i konta testowego.')
    evidence = Evidence(args.output, [os.environ.get('QA_LOGIN_EMAIL', ''), os.environ.get('QA_LOGIN_PASSWORD', '')])
    async with async_playwright() as pw:
        browser = await pw.chromium.launch(headless=not args.headed)
        try:
            for mobile in (False, True):
                device = 'mobile' if mobile else 'desktop'
                context = await browser.new_context(
                    viewport={'width': 390 if mobile else 1920, 'height': 844 if mobile else 1080},
                    is_mobile=mobile, has_touch=mobile, locale='pl-PL', color_scheme='light' if mobile else 'dark')
                await context.route('https://*.example.test/**', lambda route: route.fulfill(status=200, body='[TEST QA] Zewnętrzny sklep'))
                page = await context.new_page()
                evidence.observe(page, device)
                human = Human(page, .5, 2.5)
                if not await login(page, human, args, evidence, device):
                    await context.close()
                    continue
                async with evidence.case(page, device, 'Kanoniczne oferty bez zdjęć, list wyników i obcych modeli'):
                    await page.goto(args.base_url.rstrip('/') + '/' + args.panel_path + '/products/create', wait_until='load')
                    await wait_ui(page)
                    # Filament ładuje dolny widżet dopiero, gdy trafi do widoku.
                    await human.scroll_page()
                    await human.type(field(page, 'keyword'), args.source_url)
                    await human.click(page.get_by_role('button', name='Rozpocznij wyszukiwanie', exact=True))
                    table = page.locator('.fi-ta-content')
                    for url in (args.canonical_url, args.linked_url, args.merchant_url):
                        anchor = table.locator('a[href="' + url + '"]').filter(has_text=url).first
                        await anchor.wait_for(state='visible', timeout=90000)
                        await full_anchor(anchor, url)
                    for url in args.rejected_url + args.catalogue_url + [args.comparison_url]:
                        assert not await table.locator('a[href="' + url + '"]').count(), 'Nieprawidłowa oferta w tabeli zakupu.'
                    assert not await table.locator('a[href*="utm_source"], a[href*="/Click/Offer/"], a[href*="images.example.test"]').count()
                    assert await table.locator('a[href="' + args.canonical_url + '"]').filter(has_text=args.canonical_url).count() == 1, 'Powielono przekierowaną ofertę.'
                    result = await inspect_page(page, evidence, device, 'canonical-results-pl', args.axe_script)
                    assert result['documentWidth'] - result['viewport'] <= 2
                    assert not result.get('axe', {}).get('violations', [])
                async with evidence.case(page, device, 'Źródła są oddzielone od niepotwierdzonych ofert i nie pokazują ceny'):
                    leads = page.locator('[data-search-leads]')
                    offers = leads.locator('[data-lead-kind="offer"]')
                    references = leads.locator('[data-lead-kind="reference"]')
                    for url in [args.blocked_url, args.unavailable_url]:
                        await full_anchor(offers.locator('a[href="' + url + '"]').last, url)
                    for url in [args.forum_url, args.comparison_url] + args.catalogue_url:
                        await full_anchor(references.locator('a[href="' + url + '"]').filter(has_text=url).last, url)
                    assert 'Produkt niedostępny' in await offers.inner_text()
                    assert 'zł' not in await leads.inner_text()
                    assert not await leads.locator('input[type="checkbox"], a[href*="images.example.test"]').count()
                    for url in args.rejected_url:
                        assert not await leads.locator('a[href="' + url + '"]').count()
                async with evidence.case(page, device, 'Pełny URL w rozwijanym dzienniku i brak przewijania całej strony'):
                    progress = page.locator('[data-search-progress]')
                    toggle = progress.get_by_role('button', name='Szczegóły wyszukiwania', exact=True)
                    if await toggle.get_attribute('aria-expanded') != 'true':
                        await human.click(toggle)
                    await full_anchor(progress.locator('a[href="' + args.canonical_url + '"]').first, args.canonical_url)
                    result = await inspect_page(page, evidence, device, 'canonical-expanded-log-pl', args.axe_script)
                    assert result['documentWidth'] - result['viewport'] <= 2
                    assert not result.get('axe', {}).get('violations', [])
                async with evidence.case(page, device, 'PL/EN zachowuje dokument, sesję i pełne wyniki'):
                    await page.evaluate('window.__qaCanonicalDocument="retained"')
                    await human.click(page.get_by_role('button', name='EN', exact=True))
                    await page.get_by_text('Sources and product mentions', exact=True).wait_for(timeout=20000)
                    assert await page.evaluate('window.__qaCanonicalDocument === "retained"')
                    await full_anchor(table.locator('a[href="' + args.canonical_url + '"]').filter(has_text=args.canonical_url).first, args.canonical_url)
                    await human.click(page.get_by_role('button', name='PL', exact=True))
                    await page.get_by_text('Źródła i wzmianki o produkcie', exact=True).wait_for(timeout=20000)
                async with evidence.case(page, device, 'Oferta otwiera nową kartę bez zastępowania Cenowca'):
                    previous = page.url
                    async with page.expect_popup() as popup_info:
                        await human.click(table.locator('a[href="' + args.canonical_url + '"]').filter(has_text=args.canonical_url).first)
                    popup = await popup_info.value
                    await popup.wait_for_load_state()
                    assert page.url == previous
                    assert popup.url == args.canonical_url
                    await popup.close()
                await context.close()
                evidence.flush()
        finally:
            await browser.close()
    return evidence.exit_code()


if __name__ == '__main__':
    raise SystemExit(asyncio.run(main()))
