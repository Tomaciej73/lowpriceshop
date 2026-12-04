"""Async Google Shopping scraper using Playwright headless browser.

Google Shopping requires JavaScript rendering - raw HTTP requests receive
a JS-loader stub instead of product results. This scraper uses Playwright
(headless Chromium) to fully render the page before extracting data.

Usage::

    scraper = GoogleShoppingScraper()
    results = await scraper.search("wireless headphones", country_code="US")
"""

from __future__ import annotations

import asyncio
import logging
import random
import time
from dataclasses import dataclass
from typing import Any
from urllib.parse import urlencode, urlparse

from backend.config import settings
from backend.countries import load_countries
from backend.scraper.parser import parse_price_comparison, parse_shopping_results
from backend.google_session import GoogleSessionStore, has_google_captcha

logger = logging.getLogger(__name__)

# ---------------------------------------------------------------------------
# Country-to-Google parameter mapping
# ---------------------------------------------------------------------------


@dataclass(frozen=True, slots=True)
class CountryConfig:
    gl: str
    hl: str
    currency: str
    timezone: str
    country_code: str = ""
    google_domain: str = ""


COUNTRY_MAP: dict[str, CountryConfig] = {cc: CountryConfig(gl=info["gl"], hl=info["hl"], currency=info["currency"], timezone=info.get("timezone", "UTC"), country_code=cc, google_domain=info.get("google_domain", "")) for cc, info in load_countries().items()}

# ---------------------------------------------------------------------------
# Exceptions
# ---------------------------------------------------------------------------


class ScraperError(Exception):
    """Base exception for scraper errors."""


class CaptchaError(ScraperError):
    """Raised when Google serves a CAPTCHA instead of results."""


class VerificationRequiredError(ScraperError):
    """Google requires the operator's privacy choices before searching."""


class SessionStateError(ScraperError):
    """The configured saved session cannot be read; do not make a blank request."""


class RateLimitError(ScraperError):
    """Raised when retries are exhausted after repeated 429 responses."""


_BASE_URL = "https://www.google.com/search"
_MAX_RETRIES = 3
_BACKOFF_BASE = 3.0


@dataclass
class _RequestStats:
    total_requests: int = 0
    successful: int = 0
    rate_limited: int = 0
    captcha_blocked: int = 0
    errors: int = 0


# ---------------------------------------------------------------------------
# Browser pool - reuse a single browser instance across scrapes
# ---------------------------------------------------------------------------

_browser_lock = asyncio.Lock()
_browser = None
_playwright = None
_session_locks: dict[str, asyncio.Lock] = {}
_challenge_cooldowns: dict[str, tuple[float, tuple[str, int | None] | None]] = {}


async def _get_browser():
    """Get or create a shared Playwright browser instance."""
    global _browser, _playwright
    async with _browser_lock:
        if _browser is None or not _browser.is_connected():
            from playwright.async_api import async_playwright
            _playwright = await async_playwright().start()
            _browser = await _playwright.chromium.launch(
                headless=True,
                # The full Chromium build matches the operator's headed verifier;
                # the default headless shell is a separate browser implementation.
                channel=settings.BROWSER_CHANNEL,
                chromium_sandbox=settings.BROWSER_SANDBOX,
                args=[
                    "--disable-dev-shm-usage",
                    "--disable-gpu",
                    "--disable-extensions",
                    "--disable-background-networking",
                    "--disable-default-apps",
                    "--no-first-run",
                    "--disable-sync",
                ],
            )
            logger.info("Uruchomiono przeglądarkę Playwright: kanał=%s, wersja=%s", settings.BROWSER_CHANNEL, _browser.version)
        return _browser


async def close_browser():
    """Close the shared browser (call on app shutdown)."""
    global _browser, _playwright
    if _browser:
        await _browser.close()
        _browser = None
    if _playwright:
        await _playwright.stop()
        _playwright = None


# ---------------------------------------------------------------------------
# Scraper
# ---------------------------------------------------------------------------


class GoogleShoppingScraper:
    def __init__(self, timeout: int | None = None) -> None:
        self._timeout = timeout or settings.REQUEST_TIMEOUT
        self._stats = _RequestStats()

    @staticmethod
    def _detect_captcha(html: str) -> bool:
        return has_google_captcha(html)

    @staticmethod
    def _is_js_stub(html: str) -> bool:
        """Detect if the response is a JS-loader stub without real content."""
        return (
            len(html) < 200000
            and "not redirected within" in html.lower()
            and "<noscript>" in html.lower()
        )

    def _build_search_url(
        self,
        query: str,
        country_cfg: CountryConfig,
        num: int = 40,
        start: int = 0,
    ) -> str:
        """Build Google Shopping URL using udm=28 (current Shopping param)."""
        params: dict[str, str | int] = {
            "q": query,
            "udm": "28",
            "gl": country_cfg.gl,
            "hl": country_cfg.hl,
            "num": min(num, 100),
            "pws": "0",
        }
        if start > 0:
            params["start"] = start
        base_url = f"https://{country_cfg.google_domain}/search" if country_cfg.google_domain else _BASE_URL
        return f"{base_url}?{urlencode(params)}"

    @staticmethod
    def _get_country_config(country_code: str) -> CountryConfig:
        code = country_code.upper()
        if code in COUNTRY_MAP:
            return COUNTRY_MAP[code]
        raise ValueError(f"Unsupported country: {code}")

    async def _fetch_with_playwright(self, url: str, country_cfg: CountryConfig) -> str:
        # A country shares one Google session. Serialise its updates so concurrent
        # searches cannot overwrite newer cookies with an older snapshot.
        lock = _session_locks.setdefault(country_cfg.country_code or country_cfg.gl.upper(), asyncio.Lock())
        async with lock:
            return await self._fetch_in_session(url, country_cfg)

    async def _fetch_in_session(self, url: str, country_cfg: CountryConfig) -> str:
        """Fetch using the operator's saved session and native browser settings."""
        country = country_cfg.country_code or country_cfg.gl.upper()
        store = GoogleSessionStore(settings.BROWSER_STATE_DIR)
        profile = store.load(country)
        stamp = store.fingerprint(country)
        blocked = _challenge_cooldowns.get(country)
        if blocked and blocked[0] > time.monotonic() and blocked[1] == stamp:
            raise CaptchaError('Google nadal wymaga potwierdzenia; aktywna przerwa przed kolejną próbą.')
        ua = profile['user_agent'] if profile else None
        diagnostic = store.diagnostics(country)
        logger.info('Sesja Google: kraj=%s, stan=%s, zapis=%s, nieprzeterminowane cookies=%s.',
                    country, diagnostic['status'], diagnostic.get('saved_at'), diagnostic.get('unexpired_cookies_count', 0))
        if diagnostic['status'] in ('permission_denied', 'read_error', 'invalid_format'):
            raise SessionStateError('Nie można odczytać zapisanej sesji Google. Sprawdź uprawnienia i format profilu, zamiast ponawiać CAPTCHA.')
        browser = await _get_browser()

        context = await browser.new_context(
            locale=country_cfg.hl if '-' in country_cfg.hl else f"{country_cfg.hl}-{country}",
            timezone_id=country_cfg.timezone,
            viewport={"width": 1920, "height": 1080},
            screen={"width": 1920, "height": 1080},
            extra_http_headers={
                "Accept-Language": f"{country_cfg.hl},en;q=0.9",
                "DNT": "1",
            },
            java_script_enabled=True,
            **({'storage_state': profile['storage_state'], 'user_agent': ua} if profile else {}),
        )

        page = await context.new_page()

        try:
            self._stats.total_requests += 1
            logger.info("Pobieranie strony przez Playwright: %s", url)

            # Use the same country domain as the actual search.
            target = urlparse(url)
            await page.goto(f"{target.scheme}://{target.netloc}", wait_until="domcontentloaded", timeout=15000)
            await page.wait_for_timeout(random.randint(500, 1500))

            # Now navigate to shopping
            response = await page.goto(url, wait_until="domcontentloaded", timeout=self._timeout * 1000)

            if urlparse(page.url).path.startswith('/sorry') or self._detect_captcha(await page.content()):
                self._stats.captcha_blocked += 1
                _challenge_cooldowns[country] = (time.monotonic() + settings.BROWSER_CHALLENGE_COOLDOWN_SECONDS, stamp)
                raise CaptchaError('Google wymaga potwierdzenia CAPTCHA. Sprawdź zapisaną sesję i wyjście sieciowe usługi discovery.')

            if urlparse(page.url).hostname == 'consent.google.com':
                raise VerificationRequiredError('Google wymaga wyboru ustawień prywatności w przeglądarce operatora.')

            if response and response.status == 429:
                self._stats.rate_limited += 1
                raise RateLimitError("Google returned 429 (rate limited)")

            # Wait for shopping results to appear
            try:
                await page.wait_for_selector(
                    "div[data-docid], .sh-dgr__content, .sh-pr__product-results, "
                    "[data-sh-sr], .xcR77, div.i0X6df, div.KZmu8e, "
                    "div[data-hveid], div[jscontroller]",
                    timeout=10000,
                )
            except Exception:
                logger.debug("Nie znaleziono znanego selektora produktu; kontynuowanie analizy kodu HTML")

            # Wait for dynamic content
            await page.wait_for_timeout(2000)

            # Scroll down to trigger lazy loading
            await page.evaluate("window.scrollTo(0, document.body.scrollHeight / 2)")
            await page.wait_for_timeout(1000)

            html = await page.content()

            if self._detect_captcha(html):
                _challenge_cooldowns[country] = (time.monotonic() + settings.BROWSER_CHALLENGE_COOLDOWN_SECONDS, stamp)
                self._stats.captcha_blocked += 1
                # Save HTML for debugging
                logger.error("Wykryto CAPTCHA. Długość kodu HTML: %d", len(html))
                raise CaptchaError(
                    "Google wymaga potwierdzenia CAPTCHA. Wybierz inne źródło wyszukiwania lub skonfiguruj API dostawcy."
                )

            self._stats.successful += 1
            _challenge_cooldowns.pop(country, None)
            try:
                store.save(country, ua or await page.evaluate('navigator.userAgent'), await context.storage_state(indexed_db=True))
            except Exception as error:
                logger.warning("Nie udało się zapisać sesji Google dla kraju %s (%s).", country, type(error).__name__)
            logger.info("Pobrano %d bajtów kodu HTML przez Playwright", len(html))
            return html

        finally:
            await page.close()
            await context.close()

    async def _fetch(self, url: str, country_cfg: CountryConfig) -> str:
        """Fetch with retries and backoff."""
        last_exc: Exception | None = None

        for attempt in range(_MAX_RETRIES):
            try:
                html = await self._fetch_with_playwright(url, country_cfg)

                # If we got a JS stub instead of real content, retry
                if self._is_js_stub(html):
                    logger.warning("Próba %d zwróciła stronę wymagającą JavaScript; ponawianie…", attempt + 1)
                    await asyncio.sleep(_BACKOFF_BASE * (attempt + 1))
                    continue

                return html

            except (CaptchaError, VerificationRequiredError, SessionStateError):
                raise
            except RateLimitError:
                wait = _BACKOFF_BASE * (2 ** attempt) + random.uniform(0, 2)
                logger.warning("Osiągnięto limit zapytań; oczekiwanie %.1f s", wait)
                await asyncio.sleep(wait)
            except Exception as exc:
                last_exc = exc
                self._stats.errors += 1
                logger.error("Błąd pobierania w próbie %d: %s", attempt + 1, exc)
                await asyncio.sleep(_BACKOFF_BASE * (attempt + 1))

        raise ScraperError(f"Failed after {_MAX_RETRIES} attempts: {last_exc}")

    async def search(
        self,
        query: str,
        country_code: str,
        num_results: int = 100,
    ) -> list[dict[str, Any]]:
        """Search Google Shopping and return parsed product results."""
        country_cfg = self._get_country_config(country_code)
        all_results: list[dict[str, Any]] = []

        page_size = 40
        pages_needed = max(1, -(-num_results // page_size))

        for page_idx in range(pages_needed):
            start = page_idx * page_size
            url = self._build_search_url(query, country_cfg, page_size, start)

            logger.info(
                "Pobieranie strony %d (początek=%d), zapytanie=%r, kraj=%s",
                page_idx + 1, start, query, country_code,
            )

            html = await self._fetch(url, country_cfg)
            page_results = parse_shopping_results(html, country_code)
            all_results.extend(page_results)

            logger.info(
                "Strona %d: znaleziono %d wyników (łącznie: %d)",
                page_idx + 1, len(page_results), len(all_results),
            )

            if not page_results:
                logger.info("Pusta strona - brak kolejnych wyników")
                break

            if len(all_results) >= num_results:
                break

            if page_idx < pages_needed - 1:
                delay = random.uniform(2.0, 5.0)
                await asyncio.sleep(delay)

        trimmed = all_results[:num_results]
        logger.info("Zakończono wyszukiwanie: %d wyników dla %r w kraju %s", len(trimmed), query, country_code)
        return trimmed

    async def get_price_comparison(
        self,
        product_url: str,
        country_code: str,
    ) -> list[dict[str, Any]]:
        """Fetch all seller prices for a specific Google Shopping product."""
        country_cfg = self._get_country_config(country_code)
        sep = "&" if "?" in product_url else "?"
        url = f"{product_url}{sep}gl={country_cfg.gl}&hl={country_cfg.hl}&pws=0"

        logger.info("Pobieranie porównania cen: %s", url)
        html = await self._fetch(url, country_cfg)
        sellers = parse_price_comparison(html, country_code)
        logger.info("Porównanie cen: liczba sprzedawców: %d", len(sellers))
        return sellers

    @property
    def stats(self) -> dict[str, int]:
        return {
            "total_requests": self._stats.total_requests,
            "successful": self._stats.successful,
            "rate_limited": self._stats.rate_limited,
            "captcha_blocked": self._stats.captcha_blocked,
            "errors": self._stats.errors,
        }
