"""Offline search UX: forum references, linked offers and unverified store pages."""
from __future__ import annotations

import argparse
import asyncio
import os
from pathlib import Path
from urllib.parse import urlsplit

from playwright.async_api import async_playwright
from qa_audit import login
from qa_core import Evidence, Human, field, inspect_page, wait_ui


async def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base-url', required=True)
    parser.add_argument('--panel-path', default='panel')
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--axe-script', type=Path)
    parser.add_argument('--product-name', required=True)
    parser.add_argument('--linked-offer-url', required=True)
    parser.add_argument('--forum-url', required=True)
    parser.add_argument('--blocked-url', required=True)
    parser.add_argument('--other-offer-url', action='append', default=[])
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
                context = await browser.new_context(viewport={'width': 390 if mobile else 1920, 'height': 844 if mobile else 1080},
                    is_mobile=mobile, has_touch=mobile, locale='pl-PL', color_scheme='light' if mobile else 'dark')
                await context.route('https://*.example.test/**', lambda route: route.fulfill(status=200, body='[TEST QA] Zewnętrzna poszlaka'))
                page = await context.new_page()
                evidence.observe(page, device)
                human = Human(page, .5, 2.5)
                if not await login(page, human, args, evidence, device):
                    await context.close()
                    continue
                async with evidence.case(page, device, 'Forum prowadzi do potwierdzonej oferty, zablokowany sklep pozostaje poszlaką'):
                    await page.goto(args.base_url.rstrip('/') + '/' + args.panel_path + '/products/create', wait_until='load')
                    await wait_ui(page)
                    await human.scroll_page()
                    await human.type(field(page, 'keyword'), args.product_name)
                    await human.click(page.get_by_role('button', name='Rozpocznij wyszukiwanie', exact=True))
                    await page.locator('a[href="' + args.linked_offer_url + '"]').first.wait_for(state='attached', timeout=90000)
                    for url in args.other_offer_url:
                        await page.locator('a[href="' + url + '"]').first.wait_for(state='attached', timeout=15000)
                    leads = page.locator('[data-search-leads]')
                    await leads.wait_for(state='attached', timeout=20000)
                    assert await leads.locator('a[href="' + args.forum_url + '"]').count() == 1
                    assert await leads.locator('a[href="' + args.blocked_url + '"]').count() == 1
                    assert 'Produkt niedostępny' in await leads.inner_text()
                    assert 'zł' not in await leads.inner_text(), 'Poszlaka pokazuje niepotwierdzoną cenę jako aktualną.'
                    assert not await leads.locator('input[type="checkbox"]').count(), 'Niepotwierdzona poszlaka może zostać dodana jako zweryfikowana oferta.'
                    for anchor in await leads.locator('a').all():
                        assert await anchor.get_attribute('target') == '_blank'
                        assert 'noopener' in (await anchor.get_attribute('rel') or '')
                    result = await inspect_page(page, evidence, device, 'leads-pl', args.axe_script)
                    assert result['documentWidth'] - result['viewport'] <= 2
                    assert not result.get('axe', {}).get('violations', [])
                async with evidence.case(page, device, 'Poszlaki tłumaczą się PL/EN bez przeładowania i utraty wyników'):
                    await page.evaluate('window.__qaLeadsDocument="retained"')
                    await human.click(page.get_by_role('button', name='EN', exact=True))
                    await page.get_by_text('Additional product leads', exact=True).wait_for(timeout=20000)
                    assert await page.evaluate('window.__qaLeadsDocument === "retained"')
                    assert await page.locator('[data-search-leads] a[href="' + args.forum_url + '"]').count() == 1
                    await human.click(page.get_by_role('button', name='PL', exact=True))
                    await page.get_by_text('Dodatkowe poszlaki', exact=True).wait_for(timeout=20000)
                async with evidence.case(page, device, 'Poszlaka otwiera nową kartę i zachowuje stronę Cenowca'):
                    previous = page.url
                    async with page.expect_popup() as popup_info:
                        await human.click(page.locator('[data-search-leads] a[href="' + args.forum_url + '"]'))
                    popup = await popup_info.value
                    await popup.wait_for_load_state()
                    assert page.url == previous
                    assert popup.url == args.forum_url
                    await popup.close()
                await context.close()
                evidence.flush()
        finally:
            await browser.close()
    return evidence.exit_code()


if __name__ == '__main__':
    raise SystemExit(asyncio.run(main()))
