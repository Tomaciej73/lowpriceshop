"""Narzędzia audytu UI. Artefakty nie zawierają treści żądań ani danych sesji."""
from __future__ import annotations

import asyncio
from contextlib import asynccontextmanager
import json
from pathlib import Path
import random
import re
import time
from urllib.parse import urljoin, urlsplit, urlunsplit


class Evidence:
    def __init__(self, directory: Path, secrets: list[str]):
        self.directory = directory
        directory.mkdir(parents=True, exist_ok=True)
        self.secrets = [value for value in secrets if value]
        self.cases, self.pages, self.console, self.network = [], [], [], []
        self.failures, self.dialogs, self.notes, self.records = [], [], [], []
        self.counter = 0

    def clean(self, value):
        if isinstance(value, dict):
            cleaned = {key: self.clean(item) for key, item in value.items()}
            if isinstance(cleaned.get('html'), str):
                cleaned['html'] = re.sub(r'''(?i)\b(value|wire:snapshot|wire:initial-data)=("[^"]*"|'[^']*')''', r'\1="[ukryte]"', cleaned['html'])
            return cleaned
        if isinstance(value, list):
            return [self.clean(item) for item in value]
        if not isinstance(value, str):
            return value
        for secret in self.secrets:
            value = value.replace(secret, '[ukryte]')
        value = re.sub(r'[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}', '[e-mail]', value)
        value = re.sub(r'(?i)(Bearer\s+)[A-Za-z0-9._~+/-]+', r'\1[ukryte]', value)
        return value.replace(chr(0x2014), '-')

    def url(self, value: str) -> str:
        parts = urlsplit(value)
        # W raporcie pozostają nazwy parametrów, bez wartości wpisanych w formularzu.
        names = '&'.join(pair.split('=', 1)[0] + '=[ukryte]' for pair in parts.query.split('&') if pair)
        return self.clean(urlunsplit((parts.scheme, parts.netloc, parts.path, names, '')))

    def flush(self):
        data = {key: getattr(self, key) for key in ('cases', 'pages', 'console', 'network', 'failures', 'dialogs', 'notes', 'records')}
        (self.directory / 'results.json').write_text(json.dumps(self.clean(data), indent=2, ensure_ascii=False), encoding='utf-8')

    def exit_code(self):
        failures = any(case['status'] in ('FAIL', 'BLOCKED') for case in self.cases)
        accessibility = any(violation['impact'] in ('critical', 'serious') for page in self.pages for violation in page.get('axe', {}).get('violations', []))
        return int(failures or accessibility)

    def observe(self, page, device: str):
        page.on('console', lambda message: self.console.append({'device': device, 'page': self.url(page.url), 'type': message.type, 'text': self.clean(message.text)}) if message.type in ('error', 'warning') else None)
        page.on('pageerror', lambda error: self.console.append({'device': device, 'page': self.url(page.url), 'type': 'pageerror', 'text': self.clean(str(error))}))
        page.on('requestfailed', lambda request: self.failures.append({'device': device, 'url': self.url(request.url), 'method': request.method, 'error': request.failure}))
        page.on('response', lambda response: self.network.append({'device': device, 'url': self.url(response.url), 'status': response.status, 'method': response.request.method, 'type': response.request.resource_type}))

        async def dialog(dialog):
            self.dialogs.append({'device': device, 'page': self.url(page.url), 'type': dialog.type, 'message': self.clean(dialog.message)})
            if dialog.type == 'beforeunload':
                # Celowe wyjście z formularza testowego. Anulowanie zatrzymałoby
                # kolejne nawigacje, mimo poprawnego działania ochrony danych.
                await dialog.accept()
            else:
                await dialog.dismiss()
        page.on('dialog', dialog)

    async def screenshot(self, page, name: str, full_page=True):
        self.counter += 1
        file = f'{self.counter:03d}-{re.sub(r"[^a-zA-Z0-9_-]+", "-", name)}.png'
        # Także ujawnione hasło ma być zasłonięte w zrzucie.
        private_inputs = page.locator('input[type="password"], input[type="email"], input[type="tel"], input[autocomplete="current-password"], input[autocomplete="new-password"]')
        await page.screenshot(path=str(self.directory / file), full_page=full_page, mask=[private_inputs], animations='disabled')
        return file

    @asynccontextmanager
    async def case(self, page, device: str, name: str):
        started = time.monotonic()
        item = {'device': device, 'name': name, 'status': 'PASS'}
        try:
            yield item
        except AssertionError as error:
            item.update(status='FAIL', error=self.clean(str(error)))
        except Exception as error:
            item.update(status='BLOCKED', error=self.clean(f'{type(error).__name__}: {error}'))
        finally:
            item.update(seconds=round(time.monotonic() - started, 2), page=self.url(page.url))
            if item['status'] != 'PASS':
                try:
                    item['screenshot'] = await self.screenshot(page, device + '-' + name + '-failure')
                except Exception:
                    pass
            self.cases.append(item)
            self.flush()
            print(f"[{device}] {item['status']}: {name}", flush=True)


class Human:
    """Zwykłe zdarzenia myszy i klawiatury, z opóźnieniami i płynnym przewijaniem."""
    def __init__(self, page, minimum: float, maximum: float):
        self.page, self.minimum, self.maximum = page, minimum, maximum
        self.position = (50, 50)

    async def pause(self):
        await asyncio.sleep(random.uniform(self.minimum, self.maximum))

    async def scroll_to(self, locator):
        for _ in range(25):
            box = await locator.bounding_box()
            if not box:
                break
            height = self.page.viewport_size['height']
            if 80 <= box['y'] and box['y'] + box['height'] < height - 50:
                return
            delta = max(-350, min(350, box['y'] - height * .45))
            await self.page.mouse.wheel(0, delta)
            await asyncio.sleep(random.uniform(.08, .18))

    async def click(self, locator):
        await locator.wait_for(state='visible', timeout=12000)
        overlay = self.page.locator('.fi-sidebar-close-overlay')
        if self.page.viewport_size['width'] < 1024 and await overlay.count() and await overlay.is_visible():
            if not await locator.locator('xpath=ancestor::aside').count():
                # Zwykłe zamknięcie menu przez kliknięcie widocznego tła.
                await overlay.click(position={'x': self.page.viewport_size['width'] - 10, 'y': 110})
                await self.page.wait_for_timeout(400)
        await self.scroll_to(locator)
        box = await locator.bounding_box()
        if box:
            x, y = box['x'] + box['width'] / 2, box['y'] + box['height'] / 2
            await self.page.mouse.move(x, y, steps=random.randint(12, 24))
            self.position = (x, y)
        await self.pause()
        await locator.click(timeout=12000)
        await self.pause()

    async def type(self, locator, value: str, delay: float | None = None):
        await self.click(locator)
        await locator.press('Control+A')
        await locator.press('Backspace')
        await locator.press_sequentially(value, delay=delay or random.uniform(35, 75))
        await locator.press('Tab')
        await self.pause()

    async def scroll_page(self):
        for _ in range(18):
            before = await self.page.evaluate('scrollY')
            await self.page.mouse.wheel(0, random.randint(240, 450))
            await asyncio.sleep(random.uniform(.12, .3))
            if await self.page.evaluate('scrollY') == before:
                break


async def wait_ui(page):
    await page.wait_for_load_state('domcontentloaded')
    try:
        await page.wait_for_load_state('networkidle', timeout=7000)
    except Exception:
        pass  # Livewire polling nie powinien blokować całego scenariusza.
    await page.wait_for_timeout(450)


async def close_mobile_sidebar(page):
    overlay = page.locator('.fi-sidebar-close-overlay')
    if page.viewport_size['width'] < 1024 and await overlay.count() and await overlay.is_visible():
        await overlay.click(position={'x': page.viewport_size['width'] - 10, 'y': 110})
        await page.wait_for_timeout(400)


async def inventory(page):
    return await page.evaluate('''() => {
      const visible=e=>!!(e.getClientRects().length && getComputedStyle(e).visibility!=='hidden');
      const rect=e=>{const r=e.getBoundingClientRect();return {x:r.x,y:r.y,width:r.width,height:r.height};};
      return {title:document.title,lang:document.documentElement.lang,
        headings:[...document.querySelectorAll('h1,h2')].filter(visible).map(e=>e.innerText),
        links:[...document.querySelectorAll('a[href]')].filter(visible).map(e=>({text:e.innerText,href:e.getAttribute('href'),role:e.getAttribute('role')})),
        inputs:[...document.querySelectorAll('input,select,textarea')].filter(visible).map(e=>({id:e.id,type:e.type,placeholder:e.placeholder,required:e.required,autocomplete:e.autocomplete})),
        buttons:[...document.querySelectorAll('button')].filter(visible).map(e=>({text:e.innerText,aria:e.getAttribute('aria-label'),...rect(e)})),
        images:[...document.images].filter(visible).map(e=>({src:e.currentSrc,alt:e.alt,loaded:e.complete&&e.naturalWidth>0})),
        overflow:[...document.querySelectorAll('body *')].filter(e=>{if(!visible(e)||getComputedStyle(e).position==='fixed')return false;const r=e.getBoundingClientRect();return r.width>0&&(r.right>innerWidth+2||r.left< -2);}).slice(0,25).map(e=>({tag:e.tagName,cls:typeof e.className==='string'?e.className:'',...rect(e)})),
        viewport:innerWidth,documentWidth:document.documentElement.scrollWidth,
        body:document.body.innerText.slice(0,20000),
        performance:(()=>{const p=performance.getEntriesByType('navigation')[0];return p?{ttfbMs:p.responseStart-p.requestStart,domMs:p.domContentLoadedEventEnd-p.startTime,loadMs:p.loadEventEnd-p.startTime,transferBytes:p.transferSize}:null;})()
      };}''')


async def inspect_page(page, evidence: Evidence, device: str, name: str, axe_script: Path | None, a11y=True):
    data = await inventory(page)
    data.update(device=device, name=name, url=evidence.url(page.url))
    data['links'] = [{**item, 'href': evidence.url(urljoin(page.url, item['href'])) if not item['href'].startswith('#') else item['href']} for item in data['links']]
    data['screenshot'] = await evidence.screenshot(page, device + '-' + name)
    if axe_script and a11y:
        await page.add_script_tag(path=str(axe_script))
        data['axe'] = await page.evaluate('''async () => {
          const r=await axe.run(document,{runOnly:{type:'tag',values:['wcag2a','wcag2aa','wcag21a','wcag21aa','wcag22aa','best-practice']}});
          return {violations:r.violations.map(v=>({id:v.id,impact:v.impact,description:v.description,help:v.help,helpUrl:v.helpUrl,nodes:v.nodes.slice(0,20).map(n=>({target:n.target,summary:n.failureSummary,html:n.html}))})),incomplete:r.incomplete.map(v=>({id:v.id,nodes:v.nodes.length})),passes:r.passes.length};
        }''')
    evidence.pages.append(evidence.clean(data))
    evidence.flush()
    return data


def field(page, name):
    return page.locator(f'[id="data.{name}"]')


async def select_native_or_custom(page, human: Human, name: str, value: str, label: str | None = None):
    locator = field(page, name)
    if await locator.is_visible():
        await human.scroll_to(locator)
        await locator.select_option(value)
        await human.pause()
        return
    wrapper = locator.locator('xpath=..')
    combo = wrapper.get_by_role('combobox')
    if not await combo.count():
        combo = locator.locator('xpath=ancestor::div[contains(@class,"fi-input-wrp")][1]').locator('[role="combobox"]')
    await human.click(combo.first)
    await human.click(page.get_by_role('option', name=label or value, exact=True).last)
