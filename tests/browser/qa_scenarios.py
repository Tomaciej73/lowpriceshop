"""Scenariusze panelu. CRUD dotyczy tylko danych oznaczonych [TEST QA]."""
from __future__ import annotations

import json
import re
from urllib.parse import urlsplit

from qa_core import field, inspect_page, wait_ui


def prefix(args):
    return args.base_url + '/' + args.panel_path.strip('/')


async def admin_checks(page, human, args, evidence, device):
    async with evidence.case(page, device, 'Ustawienia: zakładki, bez zapisywania konfiguracji') as case:
        await page.goto(prefix(args) + '/app-settings-page', wait_until='load')
        await wait_ui(page)
        tabs = page.get_by_role('tab')
        case['tabs'] = await tabs.all_text_contents()
        for index in range(await tabs.count()):
            await human.click(tabs.nth(index))
            await wait_ui(page)
            data = await inspect_page(page, evidence, device, f'settings-tab-{index}', args.axe_script, a11y=(index in (0, 3)))
            assert data['documentWidth'] <= data['viewport'] + 2, f'Zakładka {index}: przewijanie poziome.'

    async with evidence.case(page, device, 'PL/EN w panelu i wyszukiwarce globalnej') as case:
        await page.goto(prefix(args) + '/products/create', wait_until='load')
        await wait_ui(page)
        sample_url = args.product_url or args.base_url
        await human.type(field(page, 'url'), sample_url)
        await page.evaluate('window.__qaDocumentMarker="retained"')
        await human.click(page.get_by_role('button', name='EN', exact=True))
        await wait_ui(page)
        case['document_retained'] = await page.evaluate('window.__qaDocumentMarker === "retained"')
        case['field_retained'] = await field(page, 'url').input_value() == sample_url
        data = await inspect_page(page, evidence, device, 'product-create-en', args.axe_script)
        case['visible_search_placeholders'] = [item['placeholder'] for item in data['inputs'] if item['type'] == 'search']
        assert case['document_retained'] and case['field_retained'], 'Utrata danych lub przeładowanie przy zmianie języka.'
        await human.click(page.get_by_role('button', name='PL', exact=True))
        await wait_ui(page)
        await page.keyboard.press('Control+k')
        await human.pause()
        case['shortcut_focus'] = await page.evaluate('({tag:document.activeElement.tagName,placeholder:document.activeElement.getAttribute("placeholder"),role:document.activeElement.getAttribute("role")})')
        case['shortcut_screenshot'] = await evidence.screenshot(page, device + '-search-shortcut')
        await page.keyboard.press('Escape')

    async with evidence.case(page, device, 'Motyw ciemny: czytelność i dostępność'):
        await page.goto(prefix(args), wait_until='load')
        await wait_ui(page)
        await human.click(page.get_by_role('button', name='Menu użytkownika', exact=True))
        await human.click(page.get_by_role('button', name='Tryb ciemny', exact=True))
        await page.keyboard.press('Escape')
        await wait_ui(page)
        assert await page.locator('html').evaluate('e=>e.classList.contains("dark")'), 'Nie włączono ciemnego motywu.'
        await inspect_page(page, evidence, device, 'dashboard-dark', args.axe_script)
        await human.click(page.get_by_role('button', name='Menu użytkownika', exact=True))
        await human.click(page.get_by_role('button', name='Tryb jasny', exact=True))
        await page.keyboard.press('Escape')

    if device == 'desktop':
        async with evidence.case(page, device, 'Dziennik administratora: szczegóły w JSON') as case:
            await page.goto(prefix(args) + '/log-messages', wait_until='load')
            await wait_ui(page)
            urls = await page.locator('a[href]').evaluate_all(r'es=>es.map(e=>e.getAttribute("href")).filter(h=>/\/log-messages\/\d+$/.test(h))')
            if urls:
                path = urlsplit(urls[0]).path
                await page.goto(args.base_url + path, wait_until='load')
            else:
                # Filament zapisuje adres rekordu jako x-on:click na wierszu.
                rows = page.locator('tr.fi-ta-row')
                assert await rows.count(), 'Brak wpisów dziennika do oceny.'
                row_link = await rows.first.get_attribute('x-on:click')
                case['row_has_navigation'] = bool(row_link)
                await human.click(rows.first.locator('td').nth(1))
            await wait_ui(page)
            case['url'] = evidence.url(page.url)
            blocks = await page.locator('pre').all_text_contents()
            parsed = []
            for block in blocks:
                try:
                    payload = json.loads(block)
                    parsed.append({'keys': list(payload), 'context_keys': list(payload.get('context', {})), 'audit_keys': list(payload.get('context', {}).get('audit', {}))})
                except (ValueError, AttributeError):
                    pass
            case['json_structure'] = parsed
            case['screenshot'] = await evidence.screenshot(page, device + '-log-details')
            assert parsed, 'Brak poprawnego JSON w bloku pre na stronie szczegółów.'


async def business_checks(page, human, args, evidence, device):
    if args.exercise_crud:
        label = f'[TEST QA] Audyt {args.run_id}'
        async with evidence.case(page, device, 'Tag: utworzenie i odczyt własnego rekordu') as case:
            await page.goto(prefix(args) + '/tags/create', wait_until='load')
            await wait_ui(page)
            await human.type(field(page, 'name'), label)
            await human.click(page.get_by_role('button', name='Utwórz', exact=True).first)
            await wait_ui(page)
            assert await page.get_by_text(label, exact=True).count(), 'Utworzony tag nie jest widoczny na liście.'
            evidence.records.append({'type': 'tag', 'name': label, 'purpose': 'QA create/read/update; do usunięcia po audycie'})
            case['screenshot'] = await evidence.screenshot(page, device + '-tag-created')
            # Obserwacja wygaszenia toasta jest mierzona od pojawienia, nie od kliknięcia.
            notifications = page.locator('.fi-no-notification:visible')
            case['toast_visible_initially'] = await notifications.count()
            await page.wait_for_timeout(6000)
            case['toast_visible_after_6s'] = await notifications.count()

        async with evidence.case(page, device, 'Tag: edycja tylko utworzonego rekordu') as case:
            # Filament ma adres edycji w komórce lub x-on:click wiersza.
            row = page.locator('tr.fi-ta-row').filter(has_text=label).first
            await human.click(row.locator('td').nth(1))
            await wait_ui(page)
            if not page.url.endswith('/edit'):
                await human.click(row.locator('button').last)
                action = page.get_by_role('link', name='Edytuj', exact=True)
                if not await action.count():
                    action = page.get_by_role('button', name='Edytuj', exact=True)
                await human.click(action.last)
                await wait_ui(page)
            assert await field(page, 'name').input_value() == label, 'Próba edycji innego rekordu - przerwano.'
            edit_url = page.url
            await human.type(field(page, 'name'), label + ' - edycja')
            await human.click(page.get_by_role('button', name=re.compile('^Zapisz( zmiany)?$'), exact=True).first)
            await wait_ui(page)
            case['edited_url'] = evidence.url(page.url)
            tag_record = next(item for item in evidence.records if item['type'] == 'tag' and item['name'] == label)
            tag_record.update(name=label + ' - edycja', edit_url=evidence.url(edit_url))
            case['screenshot'] = await evidence.screenshot(page, device + '-tag-updated')

        imported = False
        async with evidence.case(page, device, 'Sklep demonstracyjny: walidacja i import JSON') as case:
            fixture = json.loads(args.store_fixture.read_text(encoding='utf-8-sig'))
            fixture['name'] = '[TEST QA] ' + fixture['name'] + ' ' + args.run_id
            await page.goto(prefix(args) + '/stores', wait_until='load')
            await wait_ui(page)
            domain = fixture['domains'][0]['domain']
            if domain in await page.locator('body').inner_text():
                case.update(status='SKIPPED', reason='Domena ma już konfigurację. Nie zmieniono istniejącego sklepu.')
            else:
                await human.click(page.get_by_role('button', name=re.compile('^Import(uj)?$'), exact=True))
                await wait_ui(page)
                dialog = page.get_by_role('dialog').filter(has=page.locator('textarea'))
                textarea = dialog.locator('textarea').first
                await human.type(textarea, '{invalid}')
                await human.click(dialog.get_by_role('button', name=re.compile('^(Import(uj)?|Zatwierdź)$')).last)
                await wait_ui(page)
                case['invalid_json_errors'] = await page.locator('.fi-fo-field-wrp-error-message').all_text_contents()
                assert case['invalid_json_errors'], 'Import błędnego JSON nie pokazuje błędu.'
                await human.type(textarea, json.dumps(fixture, ensure_ascii=False), delay=2)
                await human.click(dialog.get_by_role('button', name=re.compile('^(Import(uj)?|Zatwierdź)$')).last)
                await wait_ui(page)
                assert await page.get_by_text(fixture['name'], exact=True).count(), 'Sklep po imporcie nie jest widoczny.'
                imported = True
                evidence.records.append({'type': 'store', 'name': fixture['name'], 'domain': domain, 'purpose': 'Sandbox scraping; do usunięcia po audycie'})
                case['screenshot'] = await evidence.screenshot(page, device + '-store-imported')

        async with evidence.case(page, device, 'Produkt: odczyt tytułu, ceny, obrazu z demonstracyjnego sklepu') as case:
            if not imported:
                case.update(status='SKIPPED', reason='Nie utworzono dedykowanej konfiguracji sklepu QA.')
            else:
                await page.goto(prefix(args) + '/products/create', wait_until='load')
                await wait_ui(page)
                product_url = args.product_url + ('&' if '?' in args.product_url else '?') + 'qa_run=' + args.run_id
                await human.type(field(page, 'url'), product_url, delay=20)
                await human.click(page.get_by_role('button', name='Utwórz', exact=True).and_(page.locator('button[type="submit"]')).first)
                for _ in range(24):
                    await page.wait_for_timeout(2500)
                    if '/products/create' not in page.url or await page.locator('.fi-fo-field-wrp-error-message:visible').count():
                        break
                await wait_ui(page)
                case['errors'] = await page.locator('.fi-fo-field-wrp-error-message').all_text_contents()
                case['body'] = evidence.clean((await page.locator('main').inner_text())[:10000])
                case['screenshot'] = await evidence.screenshot(page, device + '-product-created')
                assert '/products/create' not in page.url, 'Dodanie produktu nie zakończyło się przejściem do rekordu: ' + str(case['errors'])
                evidence.records.append({'type': 'product', 'view_url': evidence.url(page.url), 'source_url': evidence.url(product_url), 'purpose': 'Sandbox Books to Scrape; do usunięcia po audycie'})
                await inspect_page(page, evidence, device, 'product-details', args.axe_script)

    if args.search_query:
        async with evidence.case(page, device, 'Wyszukiwanie internetowe: wynik, postęp i komunikaty dostawców') as case:
            await page.goto(prefix(args) + '/products/create', wait_until='load')
            await wait_ui(page)
            await human.type(field(page, 'keyword'), args.search_query, delay=30)
            await human.click(page.get_by_role('button', name='Rozpocznij wyszukiwanie', exact=True))
            for _ in range(18):
                await page.wait_for_timeout(4000)
                body = await page.locator('main').inner_text()
                if re.search('Wyniki wyszukiwania|Nie znaleziono wyników', body) and not re.search('Trwa wyszukiwanie|Wyszukiwanie w toku', body):
                    # Pozwalamy kolejce zakończyć pierwszy cykl Livewire.
                    await page.wait_for_timeout(4000)
                    break
            await wait_ui(page)
            data = await inspect_page(page, evidence, device, 'web-search-results', args.axe_script)
            case['result_text'] = data['body']
            case['result_count'] = await page.locator('main tbody tr').count()
            case['selectable_offers'] = await page.get_by_role('checkbox', name=re.compile(r'Zaznacz\/odznacz pozycję')).count()
            case['has_results'] = 'Nie znaleziono wyników' not in data['body'] and (case['result_count'] > 0 or case['selectable_offers'] > 0)
            case['not_added'] = 'Nie dodawano ofert ani produktów znalezionych przez wyszukiwarkę.'
            assert case['has_results'], 'Wyszukiwanie nie zwróciło ofert; szczegóły w zrzucie i result_text.'
