"""Private Google browser sessions, shared by the worker and manual verifier."""

from __future__ import annotations

import json
import logging
import os
import re
import tempfile
from html.parser import HTMLParser
from functools import lru_cache
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import urlparse

logger = logging.getLogger(__name__)


@lru_cache(maxsize=1)
def google_domains() -> frozenset[str]:
    countries = json.loads((Path(__file__).resolve().parents[1] / 'countries.json').read_text(encoding='utf-8'))
    return frozenset(info['google_domain'] for info in countries.values() if info.get('google_domain'))


def is_google_host(host: str) -> bool:
    host = host.lstrip('.').lower()
    return any(host == root or host.endswith('.' + root) for root in google_domains())


class _PageText(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.ignored = []
        self.parts = []
        self.challenge_form = False

    def handle_starttag(self, tag, attrs):
        if tag in ('script', 'style', 'template', 'noscript'):
            self.ignored.append(tag)
        if not self.ignored and tag == 'form':
            attributes = dict(attrs)
            action = urlparse(attributes.get('action') or '').path
            self.challenge_form |= attributes.get('id') == 'captcha-form' or action.startswith('/sorry')

    def handle_endtag(self, tag):
        if self.ignored and tag == self.ignored[-1]:
            self.ignored.pop()

    def handle_data(self, text):
        if not self.ignored:
            self.parts.append(text)


def has_google_captcha(html: str) -> bool:
    # Google also includes reCAPTCHA resources in ordinary search pages.
    # Resource URLs and embedded JavaScript are not evidence of a challenge.
    page = _PageText()
    page.feed(html)
    text = ' '.join(' '.join(page.parts).lower().split())
    return page.challenge_form or any(marker in text for marker in (
        'detected unusual traffic', 'unusual traffic from your computer network',
        'nasze systemy wykryły nietypowy ruch',
    ))


def google_search_ready(url: str, html: str) -> bool:
    location = urlparse(url)
    host = location.hostname or ''
    return (location.scheme == 'https' and is_google_host(host)
            and host != 'consent.google.com' and location.path.startswith(('/search', '/shopping'))
            and not has_google_captcha(html))


async def google_page_status(page) -> str:
    location = urlparse(page.url)
    if location.hostname == 'consent.google.com':
        return 'privacy_required'
    if location.path.startswith('/sorry'):
        return 'captcha_required'
    # Inspect rendered elements, rather than resource references in Google's JS.
    for selector in ('#captcha-form', 'form[action*="/sorry/"]',
                     'iframe[src*="/recaptcha/"][src*="/bframe"]',
                     'iframe[src*="/recaptcha/"][src*="/anchor"]:not([src*="size=invisible"])'):
        for element in await page.locator(selector).all():
            if await element.is_visible():
                return 'captcha_required'
    text = await page.locator('body').inner_text()
    if has_google_captcha(text):
        return 'captcha_required'
    return 'ready' if text.strip() and google_search_ready(page.url, text) else 'search_results_required'


class GoogleSessionStore:
    def __init__(self, directory: str | Path | None):
        self.directory = Path(directory) if directory else None

    def path(self, country: str) -> Path | None:
        if not re.fullmatch(r"[A-Z]{2}", country):
            raise ValueError("Nieprawidłowy kod kraju sesji Google")
        return self.directory / f"{country}.json" if self.directory else None

    def fingerprint(self, country: str) -> tuple[str, int | None] | None:
        path = self.path(country)
        try:
            return (str(path.resolve()), path.stat().st_mtime_ns) if path else None
        except OSError:
            return (str(path.absolute()), None) if path else None

    def diagnostics(self, country: str) -> dict:
        """Return operator metadata only, without cookie names, values or tokens."""
        import time
        path = self.path(country)
        result = {'country': country, 'configured': path is not None, 'exists': False,
                  'readable': False, 'valid': False, 'status': 'not_configured' if path is None else 'missing'}
        if path is None:
            return result
        try:
            path.stat()
            result['exists'] = True
            path.read_bytes()
            result['readable'] = True
        except FileNotFoundError:
            return result
        except PermissionError:
            return result | {'status': 'permission_denied'}
        except OSError:
            return result | {'status': 'read_error'}
        profile = self.load(country)
        if profile is None:
            return result | {'status': 'invalid_format'}
        cookies = profile['storage_state']['cookies']
        usable = [cookie for cookie in cookies if cookie.get('expires', -1) <= 0 or cookie['expires'] > time.time()]
        return result | {'valid': True, 'status': 'loaded' if usable else 'empty_or_expired',
                         'saved_at': profile.get('saved_at'), 'confirmed_at': profile.get('confirmed_at'), 'network_mode': profile.get('network_mode', 'unknown'),
                         'cookies_count': len(cookies), 'unexpired_cookies_count': len(usable)}

    @staticmethod
    def _google_host(host: str) -> bool:
        host = host.lstrip('.').lower()
        return is_google_host(host) or host == 'recaptcha.net' or host.endswith('.recaptcha.net')

    @classmethod
    def _state(cls, state: dict) -> dict:
        if not isinstance(state, dict) or not isinstance(state.get('cookies'), list) or not isinstance(state.get('origins'), list):
            raise ValueError("Nieprawidłowy format stanu przeglądarki")
        return {
            'cookies': [cookie for cookie in state['cookies'] if cls._google_host(cookie.get('domain', ''))],
            'origins': [origin for origin in state['origins'] if cls._google_host(urlparse(origin.get('origin', '')).hostname or '')],
        }

    def load(self, country: str) -> dict | None:
        path = self.path(country)
        if path is None:
            return None
        try:
            if not path.exists():
                return None
            if path.is_symlink():
                raise ValueError("Plik sesji nie może być dowiązaniem")
            profile = json.loads(path.read_text(encoding='utf-8'))
            if profile.get('version') != 1 or profile.get('country') != country or not isinstance(profile.get('user_agent'), str) or not profile['user_agent']:
                raise ValueError("Nieprawidłowe metadane sesji")
            profile['storage_state'] = self._state(profile['storage_state'])
            return profile
        except (OSError, ValueError, TypeError, KeyError, AttributeError):
            logger.warning("Nie można odczytać zapisanej sesji Google dla kraju %s. Wymagane może być ponowne potwierdzenie.", country)
            return None

    def save(self, country: str, user_agent: str, state: dict, *, network_mode: str | None = None, confirmed: bool = False) -> Path | None:
        path = self.path(country)
        if path is None:
            return None
        profile = {'version': 1, 'country': country, 'user_agent': user_agent,
                   'saved_at': datetime.now(timezone.utc).isoformat(), 'storage_state': self._state(state)}
        previous = self.load(country)
        if network_mode is not None or previous and previous.get('network_mode'):
            profile['network_mode'] = network_mode or previous['network_mode']
        if confirmed:
            profile['confirmed_at'] = profile['saved_at']
        elif previous and previous.get('confirmed_at'):
            profile['confirmed_at'] = previous['confirmed_at']
        path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
        temporary = None
        try:
            with tempfile.NamedTemporaryFile(mode='w', encoding='utf-8', dir=path.parent, delete=False) as stream:
                temporary = Path(stream.name)
                json.dump(profile, stream, ensure_ascii=False)
            os.chmod(temporary, 0o600)
            temporary.replace(path)
            return path
        finally:
            if temporary is not None:
                temporary.unlink(missing_ok=True)
