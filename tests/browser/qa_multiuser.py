"""Public search UX and account isolation, using two disposable regular accounts.

Run against the isolated fixture environment. Credentials come from environment
variables, test data and output paths from command-line arguments.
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


def arguments():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base-url', required=True)
    parser.add_argument('--panel-path', default='panel')
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--axe-script', type=Path)
    parser.add_argument('--offer-url', required=True)
    parser.add_argument('--product-name', required=True)
    parser.add_argument('--excluded-domain', required=True)
    parser.add_argument('--common-offer-url', required=True)
    parser.add_argument('--excluded-offer-url', required=True)
    parser.add_argument('--headed', action='store_true')
    parser.add_argument('--devices', nargs='+', choices=['desktop', 'mobile'], default=['desktop', 'mobile'])
    parser.add_argument('--accounts', nargs='+', type=int, choices=[1, 2], default=[1, 2])
    return parser.parse_args()


async def account_checks(browser, args, evidence, device, account):
    mobile = device == 'mobile'
    context = await browser.new_context(viewport={'width': 390 if mobile else 1920, 'height': 844 if mobile else 1080},
        is_mobile=mobile, has_touch=mobile, locale='pl-PL', color_scheme='light' if mobile else 'dark')
    page = await context.new_page()
    name = f'{device}-account-{account}'
    evidence.observe(page, name)
    human = Human(page, .5, 2.5)
    panel = args.base_url.rstrip('/') + '/' + args.panel_path.strip('/')
    os.environ['QA_LOGIN_EMAIL'] = os.environ[f'QA_ACCOUNT_{account}_EMAIL']
    os.environ['QA_LOGIN_PASSWORD'] = os.environ[f'QA_ACCOUNT_{account}_PASSWORD']
    try:
        if not await login(page, human, args, evidence, name):
            return
        async with evidence.case(page, name, 'Preferencje są dostępne dla zwykłego użytkownika'):
            response = await page.goto(panel + '/search-preferences', wait_until='load')
            await wait_ui(page)
            assert response.status == 200
            assert await page.get_by_role('heading', name='Preferencje wyszukiwania', exact=True).is_visible()
            assert not await page.get_by_role('link', name='Użytkownicy', exact=True).is_visible()
            if account == 1:
                for label in ['Wyszukiwanie ofert', 'Moje źródła produktów']:
                    checkbox = page.get_by_label(label, exact=True)
                    if await checkbox.is_checked():
                        await human.click(checkbox)
                if not await page.get_by_text(args.excluded_domain, exact=True).count():
                    tag = page.get_by_placeholder('Dodaj domenę', exact=True)
                    await human.click(tag)
                    await tag.press_sequentially(args.excluded_domain, delay=45)
                    await tag.press('Enter')
                    await human.pause()
                await human.click(page.get_by_role('button', name='Zapisz preferencje', exact=True))
                await page.get_by_text('Zapisano preferencje wyszukiwania', exact=True).wait_for(timeout=15000)
            else:
                assert not await page.get_by_text(args.excluded_domain, exact=True).count(), 'Wykluczenie pierwszego konta pojawiło się na drugim.'
                assert await page.get_by_label('Wyszukiwanie ofert', exact=True).is_checked()
            await page.goto(panel + '/search-preferences', wait_until='load')
            await wait_ui(page)
            assert bool(await page.get_by_text(args.excluded_domain, exact=True).count()) == (account == 1)
        async with evidence.case(page, name, 'PL/EN zachowuje preferencje i dokument'):
            await page.evaluate('window.__qaPreferencesDocument="retained"')
            await human.click(page.get_by_role('button', name='EN', exact=True))
            await page.get_by_role('heading', name='Search preferences', exact=True).wait_for(timeout=20000)
            assert await page.evaluate('window.__qaPreferencesDocument === "retained"')
            assert bool(await page.get_by_text(args.excluded_domain, exact=True).count()) == (account == 1)
            await human.click(page.get_by_role('button', name='PL', exact=True))
            await page.get_by_role('heading', name='Preferencje wyszukiwania', exact=True).wait_for(timeout=20000)
            data = await inspect_page(page, evidence, name, 'preferences', args.axe_script)
            assert data['documentWidth'] - data['viewport'] <= 2
            assert not data.get('axe', {}).get('violations', [])
        async with evidence.case(page, name, 'Wyszukiwanie po URL rozpoznaje produkt i zwraca oferty'):
            await page.goto(panel + '/products/create', wait_until='load')
            await wait_ui(page)
            await human.scroll_page()
            await field(page, 'keyword').wait_for(state='visible', timeout=30000)
            await human.type(field(page, 'keyword'), args.offer_url)
            await human.click(page.get_by_role('button', name='Rozpocznij wyszukiwanie', exact=True))
            await page.locator('a[href="' + args.common_offer_url + '"]').first.wait_for(state='attached', timeout=90000)
            await page.locator('a[href="' + args.offer_url + '"]').first.wait_for(state='attached', timeout=20000)
            if account == 1:
                assert not await page.locator('a[href="' + args.excluded_offer_url + '"]').count(), 'Nie zastosowano osobistego wykluczenia domeny.'
            else:
                await page.locator('a[href="' + args.excluded_offer_url + '"]').first.wait_for(state='attached', timeout=20000)
            assert args.product_name in await page.locator('body').inner_text()
            data = await inspect_page(page, evidence, name, 'url-search-results', args.axe_script)
            assert data['documentWidth'] - data['viewport'] <= 2
            assert not data.get('axe', {}).get('violations', [])
        async with evidence.case(page, name, 'Wyszukiwanie bez zapisywania obserwowanego produktu'):
            await page.goto(panel + '/products', wait_until='load')
            await wait_ui(page)
            assert not await page.get_by_role('link', name=args.product_name, exact=True).count(), 'Samo wyszukanie zapisało produkt.'
    finally:
        await context.close()
        evidence.flush()


async def main():
    args = arguments()
    if urlsplit(args.base_url).hostname not in ('127.0.0.1', 'localhost'):
        raise SystemExit('Ten scenariusz wymaga lokalnego środowiska z kontami jednorazowymi.')
    secrets = [os.environ.get(f'QA_ACCOUNT_{account}_{key}', '') for account in (1, 2) for key in ('EMAIL', 'PASSWORD')]
    evidence = Evidence(args.output, secrets)
    async with async_playwright() as pw:
        browser = await pw.chromium.launch(headless=not args.headed)
        try:
            for device in args.devices:
                for account in args.accounts:
                    await account_checks(browser, args, evidence, device, account)
        finally:
            await browser.close()
    return evidence.exit_code()


if __name__ == '__main__':
    raise SystemExit(asyncio.run(main()))
