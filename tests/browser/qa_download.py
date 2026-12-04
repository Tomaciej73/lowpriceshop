"""Sprawdzenie pobierania raportu diagnostycznego przez interfejs panelu."""
import argparse
import asyncio
import os
from pathlib import Path
from playwright.async_api import async_playwright
from qa_audit import login
from qa_core import Evidence, Human, wait_ui


async def run(args):
    evidence = Evidence(args.output.resolve(), [os.environ.get('QA_LOGIN_EMAIL', ''), os.environ.get('QA_LOGIN_PASSWORD', '')])
    async with async_playwright() as pw:
        browser = await pw.chromium.launch(headless=True)
        context = await browser.new_context(viewport={'width': 1920, 'height': 1080}, locale='pl-PL', accept_downloads=True)
        page = await context.new_page()
        evidence.observe(page, 'download')
        human = Human(page, .5, 2.5)
        if await login(page, human, args, evidence, 'download'):
            async with evidence.case(page, 'download', 'Pobranie raportu diagnostycznego z panelu') as case:
                await page.goto(args.base_url + '/' + args.panel_path.strip('/') + '/log-messages', wait_until='load')
                await wait_ui(page)
                async with page.expect_download(timeout=30000) as event:
                    await human.click(page.get_by_role('button', name='Pobierz raport diagnostyczny', exact=True))
                download = await event.value
                assert await download.failure() is None, 'Przeglądarka zgłosiła błąd pobierania.'
                raw = Path(await download.path()).read_text(encoding='utf-8-sig')
                password = os.environ.get('QA_LOGIN_PASSWORD')
                case['contains_login_password'] = bool(password and password in raw)
                case['bytes'] = len(raw.encode('utf-8'))
                case['suggested_filename'] = download.suggested_filename
                assert not case['contains_login_password'], 'Raport zawiera hasło konta testowego.'
                assert raw.strip(), 'Pobrano pusty plik.'
                target = evidence.directory / 'diagnostyka-redacted.txt'
                target.write_text(evidence.clean(raw), encoding='utf-8')
                case['file'] = target.name
                case['screenshot'] = await evidence.screenshot(page, 'diagnostic-download')
        await context.close()
        await browser.close()
    evidence.flush()
    return evidence.exit_code()


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base-url', required=True)
    parser.add_argument('--panel-path', default='panel')
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    args.base_url = args.base_url.rstrip('/')
    if not args.base_url.startswith('https://'):
        parser.error('Wymagany jest HTTPS.')
    raise SystemExit(asyncio.run(run(args)))
