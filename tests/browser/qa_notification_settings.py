"""Lokalny test stanu monitoringu, zapisu preferencji i błędu konfiguracji SMTP.

Wymaga jednorazowego konta administratora, zdrowego produktu i syntetycznej
konfiguracji SMTP z hasłem, bez loginu. Nie używać na produkcji.
"""
from __future__ import annotations

import argparse
import asyncio
import os
from pathlib import Path
from urllib.parse import urlsplit

from playwright.async_api import async_playwright
from qa_audit import login
from qa_core import Evidence, Human, inspect_page, wait_ui


async def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base-url', required=True)
    parser.add_argument('--panel-path', default='panel')
    parser.add_argument('--product-id', required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--axe-script', type=Path)
    parser.add_argument('--headed', action='store_true')
    args = parser.parse_args()
    if urlsplit(args.base_url).hostname not in ('127.0.0.1', 'localhost'):
        raise SystemExit('Scenariusz wymaga lokalnej konfiguracji QA bez rzeczywistej wysyłki.')
    evidence = Evidence(args.output, [os.environ.get('QA_LOGIN_EMAIL', ''), os.environ.get('QA_LOGIN_PASSWORD', '')])
    async with async_playwright() as pw:
        browser = await pw.chromium.launch(headless=not args.headed)
        try:
            for mobile in (False, True):
                device = 'mobile' if mobile else 'desktop'
                context = await browser.new_context(viewport={'width': 390 if mobile else 1920, 'height': 844 if mobile else 1080},
                    is_mobile=mobile, has_touch=mobile, locale='pl-PL', color_scheme='light' if mobile else 'dark')
                page = await context.new_page()
                evidence.observe(page, device)
                human = Human(page, .5, 2.5)
                if not await login(page, human, args, evidence, device):
                    await context.close()
                    continue
                prefix = args.base_url.rstrip('/') + '/' + args.panel_path.strip('/')
                async with evidence.case(page, device, 'Zdrowy monitoring pokazuje pozytywny stan, bez przycisku ostrzeżenia'):
                    await page.goto(prefix, wait_until='load')
                    await wait_ui(page)
                    panel = page.locator('[aria-labelledby="pb-attention"]')
                    assert 'Stan monitorowania' in await panel.inner_text()
                    assert 'Wszystkie oferty sprawdzono poprawnie' in await panel.inner_text()
                    assert 'Wymaga uwagi' not in await panel.inner_text()
                    assert not await panel.get_by_role('button').count()
                    await page.evaluate('window.__qaNotificationDocument="retained"')
                    await human.click(page.get_by_role('button', name='EN', exact=True))
                    await panel.get_by_text('Monitoring status', exact=True).wait_for()
                    assert await page.evaluate('window.__qaNotificationDocument === "retained"')
                    await human.click(page.get_by_role('button', name='PL', exact=True))
                    result = await inspect_page(page, evidence, device, 'healthy-monitoring', args.axe_script)
                    assert result['documentWidth'] - result['viewport'] <= 2
                    assert not result.get('axe', {}).get('violations', [])
                async with evidence.case(page, device, 'Przycisk zapisu jest dopasowany do tekstu i zapisuje preferencje'):
                    await page.goto(prefix + '/search-preferences', wait_until='load')
                    await wait_ui(page)
                    await human.scroll_page()
                    button = page.get_by_role('button', name='Zapisz preferencje', exact=True)
                    await button.wait_for(state='visible')
                    box = await button.bounding_box()
                    assert box and 80 < box['width'] < min(300, page.viewport_size['width'] - 80), 'Przycisk nadal zajmuje całą szerokość.'
                    await human.click(button)
                    await page.get_by_text('Zapisano preferencje wyszukiwania', exact=True).wait_for(timeout=15000)
                    result = await inspect_page(page, evidence, device, 'preferences-saved', args.axe_script)
                    assert result['documentWidth'] - result['viewport'] <= 2
                    assert not result.get('axe', {}).get('violations', [])
                async with evidence.case(page, device, 'Brak loginu daje konkretny błąd testu powiadomienia i toast znika'):
                    await page.goto(prefix + '/products/' + args.product_id, wait_until='load')
                    await wait_ui(page)
                    await human.scroll_page()
                    test_button = page.get_by_role('button', name='Test', exact=True).first
                    await human.scroll_to(test_button)
                    await human.pause()
                    # Obserwuj toast od razu, bez opóźnienia po kliknięciu: znika po 5 s.
                    await test_button.click()
                    toast = page.locator('.fi-no-notification:visible').filter(has_text='Powiadomienie testowe nie powiodło się').first
                    await toast.wait_for(state='visible', timeout=15000)
                    text = await toast.inner_text()
                    assert 'brakuje loginu' in text
                    assert 'synthetic-only-password' not in text
                    await evidence.screenshot(page, device + '-smtp-username-missing')
                    await toast.wait_for(state='hidden', timeout=7000)
                await context.close()
                evidence.flush()
        finally:
            await browser.close()
    return evidence.exit_code()


if __name__ == '__main__':
    raise SystemExit(asyncio.run(main()))
