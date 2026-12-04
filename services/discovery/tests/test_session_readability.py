import asyncio
from unittest.mock import AsyncMock

import pytest

from backend.config import settings
from backend.google_session import GoogleSessionStore
from backend.scraper import google_shopping as scraper
from backend.services.search import SearchService


def test_an_unreadable_saved_session_never_launches_an_empty_google_browser(monkeypatch, tmp_path):
    monkeypatch.setattr(settings, 'BROWSER_STATE_DIR', str(tmp_path))
    monkeypatch.setattr(scraper, '_challenge_cooldowns', {})
    monkeypatch.setattr(scraper, '_session_locks', {})
    monkeypatch.setattr(GoogleSessionStore, 'load', lambda *args: None)
    monkeypatch.setattr(GoogleSessionStore, 'diagnostics', lambda *args: {'status': 'permission_denied', 'saved_at': None, 'unexpired_cookies_count': 0})
    browser = AsyncMock()
    monkeypatch.setattr(scraper, '_get_browser', browser)
    worker = scraper.GoogleShoppingScraper()
    with pytest.raises(scraper.SessionStateError):
        asyncio.run(worker._fetch_in_session('https://google.pl/search?q=fixture', worker._get_country_config('PL')))
    browser.assert_not_awaited()


def test_permission_errors_have_their_own_diagnostic_and_pause_without_claiming_captcha(monkeypatch, tmp_path):
    monkeypatch.setattr(settings, 'BROWSER_STATE_DIR', str(tmp_path))
    worker = SearchService()
    worker._backend = 'playwright'

    async def unreadable(*args):
        raise scraper.SessionStateError('fixture unreadable')

    monkeypatch.setattr(worker, '_search_country', unreadable)
    diagnostics = []
    asyncio.run(worker.search('fixture', ['PL', 'DE'], diagnostics=diagnostics))
    assert [row['status'] for row in diagnostics] == ['session_unreadable', 'session_paused']


def test_unreadable_sessions_are_not_retried_or_relabelled_as_an_unknown_provider_error(monkeypatch):
    worker = scraper.GoogleShoppingScraper()
    fetch = AsyncMock(side_effect=scraper.SessionStateError('fixture unreadable'))
    monkeypatch.setattr(worker, '_fetch_with_playwright', fetch)
    with pytest.raises(scraper.SessionStateError):
        asyncio.run(worker._fetch('https://google.pl/search?q=fixture', worker._get_country_config('PL')))
    assert fetch.await_count == 1
