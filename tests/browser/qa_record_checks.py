"""Dokończenie testów własnych rekordów QA oraz opcjonalne ich usunięcie.

Wymaga wyników z wcześniejszego uruchomienia. Nie wyszukuje rekordów do
usunięcia po samym ogólnym prefiksie, tylko po pełnej nazwie z tych wyników.
"""
import argparse
import asyncio
from datetime import datetime, timezone
import json
import os
from pathlib import Path
import re
from urllib.parse import urlsplit

from playwright.async_api import async_playwright
from qa_audit import login
from qa_core import Evidence, Human, field, inspect_page, wait_ui
from qa_scenarios import business_checks


async def remove_current(page, human):
    await human.click(page.get_by_role('button', name='Usuń', exact=True).first)
    dialog = page.locator('.fi-modal-window:visible').filter(has_text='Usuń').last
    await dialog.wait_for(state='visible')
    await human.click(dialog.get_by_role('button', name='Usuń', exact=True).last)
    await dialog.wait_for(state='hidden', timeout=30000)
    await wait_ui(page)


async def run(args):
    args.min_delay, args.max_delay = .5, 2.5
    args.run_id = datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%SZ')
    args.exercise_crud = False
    old_records = json.loads(args.source_results.read_text(encoding='utf-8'))['records']
    evidence = Evidence(args.output.resolve(), [os.environ.get('QA_LOGIN_EMAIL', ''), os.environ.get('QA_LOGIN_PASSWORD', '')])
    panel = args.base_url + '/' + args.panel_path.strip('/')
    async with async_playwright() as pw:
        browser = await pw.chromium.launch(headless=True)
        context = await browser.new_context(viewport={'width': 1920, 'height': 1080}, locale='pl-PL', timezone_id='Europe/Warsaw')
        page = await context.new_page()
        page.set_default_timeout(12000)
        evidence.observe(page, 'records')
        human = Human(page, .5, 2.5)
        if not await login(page, human, args, evidence, 'records'):
            await browser.close()
            return

        tag_edit_url, tag_name = None, None
        async with evidence.case(page, 'records', 'Tag QA: zapis edycji i ponowny odczyt') as case:
            tag = next(item for item in old_records if item['type'] == 'tag')
            assert tag['name'].startswith('[TEST QA] ')
            await page.goto(panel + '/tags', wait_until='load')
            await wait_ui(page)
            row = page.locator('tr.fi-ta-row').filter(has_text=tag['name'])
            assert await row.count() == 1, 'Nie znaleziono jednoznacznego rekordu z poprzedniego testu.'
            await human.click(row.locator('td').nth(1))
            await wait_ui(page)
            assert await field(page, 'name').input_value() == tag['name']
            tag_edit_url = page.url
            tag_name = tag['name'] + ' - edycja QA'
            await human.type(field(page, 'name'), tag_name)
            await human.click(page.get_by_role('button', name=re.compile('^Zapisz( zmiany)?$'), exact=True).first)
            await page.wait_for_timeout(2000)
            await page.goto(tag_edit_url, wait_until='load')
            await wait_ui(page)
            assert await field(page, 'name').input_value() == tag_name, 'Zmiana tagu nie została zapisana.'
            evidence.records.append({'type': 'tag', 'name': tag_name, 'edit_url': evidence.url(tag_edit_url)})
            case['screenshot'] = await evidence.screenshot(page, 'tag-edited-readback')

        store_edit_url, store = None, None
        async with evidence.case(page, 'records', 'Konfiguracja sklepu QA: odczyt i właściwa waluta') as case:
            store = next(item for item in old_records if item['type'] == 'store')
            assert store['name'].startswith('[TEST QA] ')
            await page.goto(panel + '/stores', wait_until='load')
            await wait_ui(page)
            row = page.locator('tr.fi-ta-row').filter(has_text=store['name'])
            assert await row.count() == 1, 'Brak jednoznacznego sklepu QA.'
            case['row_text'] = await row.inner_text()
            await human.click(row.locator('td').nth(1))
            await wait_ui(page)
            assert await field(page, 'name').input_value() == store['name']
            store_edit_url = page.url
            case['screenshot'] = await evidence.screenshot(page, 'qa-store-readback')

        product_edit_url, product_view_url, expected_title = None, None, None
        async with evidence.case(page, 'records', 'Produkt QA: utworzenie z URL, cena i obraz') as case:
            assert store_edit_url, 'Nie potwierdzono konfiguracji sklepu QA.'
            previous_product = next((item for item in old_records if item['type'] == 'product' and item.get('view_url')), None)
            if args.resume_existing and previous_product:
                source_url = previous_product['source_url']
                product_view_url = args.base_url + urlsplit(previous_product['view_url']).path
                await page.goto(product_view_url, wait_until='load')
                case['resumed'] = True
            else:
                await page.goto(panel + '/products/create', wait_until='load')
                await wait_ui(page)
                source_url = args.product_url + ('&' if '?' in args.product_url else '?') + 'qa_run=' + args.run_id
                await human.type(field(page, 'url'), source_url, delay=20)
                submit = page.get_by_role('button', name='Utwórz', exact=True).and_(page.locator('button[type="submit"]')).first
                await human.click(submit)
                for _ in range(24):
                    await page.wait_for_timeout(2500)
                    if '/products/create' not in page.url or await page.locator('.fi-fo-field-wrp-error-message:visible').count():
                        break
            await wait_ui(page)
            case['errors'] = await page.locator('.fi-fo-field-wrp-error-message').all_text_contents()
            case['toasts'] = await page.locator('.fi-no-notification:visible').all_text_contents()
            case['screenshot'] = await evidence.screenshot(page, 'product-from-url')
            assert '/products/create' not in page.url, 'Nie utworzono produktu: ' + str(case['errors'] or case['toasts'])
            product_view_url = page.url
            data = await inspect_page(page, evidence, 'records', 'product-overview', args.axe_script)
            case['body'] = data['body']
            case['images'] = data['images']
            evidence.records.append({'type': 'product', 'view_url': evidence.url(product_view_url), 'source_url': evidence.url(source_url)})
            assert args.expected_source_price in data['body'] or args.expected_source_price.replace('.', ',') in data['body'], 'Brak oczekiwanej ceny źródłowej w szczegółach produktu.'
            assert all(item['loaded'] for item in data['images']), 'Obraz produktu nie został załadowany.'

        async with evidence.case(page, 'records', 'Produkt QA: edycja nazwy, zakładki historii i mobile') as case:
            assert product_view_url, 'Nie utworzono produktu QA.'
            links = await page.locator('a[href]').evaluate_all('es=>es.map(e=>({text:e.innerText,href:e.getAttribute("href")}))')
            edit = next((item['href'] for item in links if '/products/' in item['href'] and item['href'].endswith('/edit')), None)
            if edit:
                product_edit_url = args.base_url + urlsplit(edit).path
                await page.goto(product_edit_url, wait_until='load')
            else:
                await human.click(page.get_by_role('button', name=re.compile('Edytuj')).first)
                product_edit_url = page.url
            await wait_ui(page)
            assert await field(page, 'title').input_value(), 'Brak tytułu pobranego ze sklepu.'
            expected_title = '[TEST QA] Produkt ' + args.run_id
            # Ctrl+A ma osobny test, ponieważ aplikacja przechwytuje ten skrót.
            await human.click(field(page, 'title'))
            await field(page, 'title').press('Home')
            await field(page, 'title').press('Shift+End')
            await field(page, 'title').press('Backspace')
            await field(page, 'title').press_sequentially(expected_title, delay=40)
            await field(page, 'title').press('Tab')
            await human.click(page.get_by_role('button', name=re.compile('^Zapisz( zmiany)?$'), exact=True).first)
            await page.wait_for_timeout(2500)
            await page.goto(product_view_url, wait_until='load')
            await wait_ui(page)
            assert expected_title in await page.locator('h1').inner_text(), 'Edycja nazwy nie utrwaliła się.'
            evidence.records[-1].update(name=expected_title, edit_url=evidence.url(product_edit_url))
            for name in ('Analiza cen', 'Historia cen'):
                tab = page.get_by_role('tab', name=re.compile('^' + re.escape(name)))
                if await tab.count():
                    await human.click(tab.first)
                    await wait_ui(page)
                    await inspect_page(page, evidence, 'records', 'product-tab-' + name, args.axe_script)
            await page.set_viewport_size({'width': 390, 'height': 844})
            await page.reload(wait_until='load')
            await wait_ui(page)
            from qa_core import close_mobile_sidebar
            await close_mobile_sidebar(page)
            data = await inspect_page(page, evidence, 'records-mobile', 'product-details', args.axe_script)
            assert data['documentWidth'] <= data['viewport'] + 2, 'Szczegóły produktu mają poziome przewijanie.'
            await page.set_viewport_size({'width': 1920, 'height': 1080})
            case['edited_title'] = expected_title

        if product_edit_url:
            async with evidence.case(page, 'records', 'Regresja: Ctrl+A w polu tytułu nie uruchamia innej operacji') as case:
                await page.goto(product_edit_url, wait_until='load')
                await wait_ui(page)
                await human.click(field(page, 'title'))
                await field(page, 'title').press('Control+a')
                await page.wait_for_timeout(2000)
                case['unexpected_modal'] = await page.locator('.fi-modal-window:visible').count()
                case['screenshot'] = await evidence.screenshot(page, 'ctrl-a-title-regression')
                assert not case['unexpected_modal'], 'Ctrl+A w polu tytułu otwiera okno dodawania adresu URL zamiast zaznaczyć tekst.'
            await page.keyboard.press('Escape')
            await page.wait_for_timeout(600)

        # Osobne wyszukiwanie korzysta z istniejącego produktu, niczego nie dodaje.
        await business_checks(page, human, args, evidence, 'records')

        if args.cleanup:
            if product_edit_url:
                async with evidence.case(page, 'records', 'Usunięcie wyłącznie produktu utworzonego przez ten test'):
                    await page.goto(product_edit_url, wait_until='load')
                    await wait_ui(page)
                    assert await field(page, 'title').input_value() == expected_title, 'Ochrona przed usunięciem innego produktu.'
                    await remove_current(page, human)
                    evidence.records.append({'type': 'product', 'name': expected_title, 'cleanup': 'deleted'})
            if tag_edit_url:
                async with evidence.case(page, 'records', 'Tag QA: usunięcie i brak na liście'):
                    await page.goto(tag_edit_url, wait_until='load')
                    await wait_ui(page)
                    assert await field(page, 'name').input_value() == tag_name
                    await remove_current(page, human)
                    assert not await page.get_by_text(tag_name, exact=True).count(), 'Tag nadal istnieje na liście.'
                    evidence.records.append({'type': 'tag', 'name': tag_name, 'cleanup': 'deleted'})
            if store_edit_url:
                async with evidence.case(page, 'records', 'Usunięcie własnej konfiguracji sklepu QA'):
                    await page.goto(store_edit_url, wait_until='load')
                    await wait_ui(page)
                    assert await field(page, 'name').input_value() == store['name']
                    await remove_current(page, human)
                    evidence.records.append({'type': 'store', 'name': store['name'], 'cleanup': 'deleted'})
        await context.close()
        await browser.close()
    evidence.flush()
    return evidence.exit_code()


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base-url', required=True)
    parser.add_argument('--panel-path', default='panel')
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--source-results', type=Path, required=True)
    parser.add_argument('--product-url', required=True)
    parser.add_argument('--expected-source-price', required=True)
    parser.add_argument('--search-query')
    parser.add_argument('--axe-script', type=Path)
    parser.add_argument('--cleanup', action='store_true')
    parser.add_argument('--resume-existing', action='store_true')
    args = parser.parse_args()
    args.base_url = args.base_url.rstrip('/')
    if not args.base_url.startswith('https://') or not args.product_url.startswith('https://'):
        parser.error('Wymagany jest HTTPS.')
    raise SystemExit(asyncio.run(run(args)))
