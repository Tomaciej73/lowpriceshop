"""Manually confirm Google in a visible browser using the VPS connection."""

from __future__ import annotations

import argparse
import asyncio
import json
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from backend.google_session import GoogleSessionStore, google_search_ready
from playwright.async_api import async_playwright


async def verify(args):
    country = args.countries[args.country]
    store = GoogleSessionStore(args.state_dir)
    profile = store.load(args.country)
    async with async_playwright() as pw:
        browser = await pw.chromium.launch(headless=False, proxy={'server': args.proxy} if args.proxy else None)
        try:
            options = {'locale': f"{country['hl']}-{args.country}",
                       'timezone_id': country.get('timezone', 'UTC'), 'viewport': {'width': 1920, 'height': 1080}}
            if profile:
                options.update(user_agent=profile['user_agent'], storage_state=profile['storage_state'])
            context = await browser.new_context(**options)
            page = await context.new_page()
            await page.goto('https://www.google.com', wait_until='domcontentloaded')
            print('W otwartej przeglądarce zaakceptuj własne ustawienia prywatności i wykonaj wyszukiwanie w Google Shopping.')
            print('Rozwiąż CAPTCHA ręcznie, jeżeli Google ją wyświetli. Nie musisz logować się na konto Google.')
            print('Połączenie powinno wychodzić przez ten sam VPS co usługa discovery.')
            while True:
                answer = await asyncio.to_thread(input, 'Po otwarciu wyników naciśnij Enter, aby zapisać sesję (q = anuluj): ')
                if answer.strip().lower() == 'q':
                    return 1
                page = context.pages[-1]
                if not google_search_ready(page.url, await page.content()):
                    print('Otwórz wyniki wyszukiwania Google i dokończ potwierdzenie, jeśli jest wymagane.')
                    continue
                ua = await page.evaluate('navigator.userAgent')
                path = store.save(args.country, ua, await context.storage_state(indexed_db=True))
                print(f'Zapisano sesję kraju {args.country}: {path}. Plik zawiera prywatne cookies — pozostaw go poza repozytorium.')
                print('Google może ponownie zażądać potwierdzenia; zapis sesji nie wyłącza CAPTCHA.')
                return 0
        finally:
            await browser.close()


def main():
    countries = json.loads((Path(__file__).resolve().parents[1] / 'countries.json').read_text(encoding='utf-8'))
    parser = argparse.ArgumentParser(description='Ręczne potwierdzenie Google i zapis sesji do wykorzystania przez discovery.')
    parser.add_argument('--country', required=True, choices=sorted(countries))
    parser.add_argument('--state-dir', required=True, help='Prywatny katalog plików sesji, poza repozytorium i katalogiem publicznym')
    parser.add_argument('--proxy', help='Proxy prowadzące przez VPS, np. socks5://127.0.0.1:1080')
    args = parser.parse_args()
    args.countries = countries
    try:
        return asyncio.run(verify(args))
    except (Exception, KeyboardInterrupt) as error:
        print(f'Nie zapisano sesji Google ({type(error).__name__}).', file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
