"""Private Google browser sessions, shared by the worker and manual verifier."""

from __future__ import annotations

import json
import logging
import os
import re
import tempfile
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import urlparse

logger = logging.getLogger(__name__)


def has_google_captcha(html: str) -> bool:
    lower = html.lower()
    return any(marker in lower for marker in ('detected unusual traffic', '/recaptcha/', 'sorry/index', 'our systems have detected'))


def google_search_ready(url: str, html: str) -> bool:
    location = urlparse(url)
    host = location.hostname or ''
    return (location.scheme == 'https' and (host == 'google.com' or host.endswith('.google.com'))
            and host != 'consent.google.com' and location.path.startswith('/search')
            and not has_google_captcha(html))


class GoogleSessionStore:
    def __init__(self, directory: str | Path | None):
        self.directory = Path(directory) if directory else None

    def path(self, country: str) -> Path | None:
        if not re.fullmatch(r"[A-Z]{2}", country):
            raise ValueError("Nieprawidłowy kod kraju sesji Google")
        return self.directory / f"{country}.json" if self.directory else None

    @staticmethod
    def _google_host(host: str) -> bool:
        host = host.lstrip('.').lower()
        return any(host == root or host.endswith('.' + root) for root in ('google.com', 'recaptcha.net'))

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
        if path is None or not path.exists():
            return None
        try:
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

    def save(self, country: str, user_agent: str, state: dict) -> Path | None:
        path = self.path(country)
        if path is None:
            return None
        profile = {'version': 1, 'country': country, 'user_agent': user_agent,
                   'saved_at': datetime.now(timezone.utc).isoformat(), 'storage_state': self._state(state)}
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
