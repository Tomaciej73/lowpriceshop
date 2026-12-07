"""Search service -- orchestrates Google Shopping scraping across countries.

Uses the renewable Free plan of SerpApi when an API key is configured,
or the local browser when browser searches are enabled.
"""

from __future__ import annotations

import asyncio
import logging
import re
import time
from datetime import date
from typing import Any

import httpx

from backend.config import settings
from backend.countries import resolve_country_codes
from backend.stores.registry import (
    COUNTRY_INFO,
    is_reputable_store,
    is_reputable_store_by_name,
    find_domain_by_store_name,
)

logger = logging.getLogger(__name__)


class BrowserPausedError(Exception):
    """The shared egress is cooling down; no provider request was attempted."""


class SerpApiQuotaError(Exception):
    """SerpApi did not confirm an available renewable free allowance."""


class SearchService:
    """Facade for multi-country Google Shopping searches."""

    def __init__(self) -> None:
        self._semaphore = asyncio.Semaphore(settings.MAX_CONCURRENT_SCRAPES)
        self._serpapi_lock = asyncio.Lock()
        self._backend = self._detect_backend()
        self._browser_pause: dict[str, Any] | None = None
        logger.info("Moduł wyszukiwania: %s", self._backend)

    @staticmethod
    def _detect_backend() -> str:
        if settings.SERPAPI_KEY:
            return "serpapi"
        return "unavailable" if settings.API_ONLY else "playwright"

    def browser_pause_status(self) -> dict[str, Any]:
        from backend.google_session import GoogleSessionStore
        pause = self._browser_pause
        if not pause or pause['until'] <= time.monotonic():
            self._browser_pause = None
            return {'paused': False, 'retry_after_seconds': 0}
        store = GoogleSessionStore(settings.BROWSER_STATE_DIR)
        if pause['reason'] == 'session_unreadable' and any(store.diagnostics(cc)['valid'] for cc in pause['sessions']):
            self._browser_pause = None
            return {'paused': False, 'retry_after_seconds': 0}
        refreshed = False
        for cc, (stamp, confirmed_at) in pause['sessions'].items():
            if store.fingerprint(cc) != stamp:
                profile = store.load(cc) or {}
                if profile.get('confirmed_at') and profile['confirmed_at'] != confirmed_at:
                    refreshed = True
                    break
        if refreshed:
            self._browser_pause = None
            logger.info('Zmieniono zapisaną sesję Google; odblokowano kontrolowaną próbę wyszukiwania.')
            return {'paused': False, 'retry_after_seconds': 0}
        return {'paused': True, 'reason': pause['reason'], 'country': pause['country'],
                'retry_after_seconds': max(1, int(pause['until'] - time.monotonic()))}

    def pause_browser(self, reason: str, country: str) -> None:
        from backend.google_session import GoogleSessionStore
        store = GoogleSessionStore(settings.BROWSER_STATE_DIR)
        if self.browser_pause_status()['paused']:
            return
        self._browser_pause = {'until': time.monotonic() + settings.BROWSER_CHALLENGE_COOLDOWN_SECONDS,
                               'reason': reason, 'country': country,
                               'sessions': {cc: (store.fingerprint(cc), (store.load(cc) or {}).get('confirmed_at')) for cc in COUNTRY_INFO}}
        logger.warning('Wstrzymano kolejne próby Google Shopping po blokadzie (%s, %s). Pozostałe źródła wyszukiwania pozostają dostępne.', country, reason)

    def paused_status(self) -> str:
        return 'session_paused' if self._browser_pause and self._browser_pause['reason'] == 'session_unreadable' else 'captcha_paused'

    async def search(
        self,
        query: str,
        countries: list[str],
        max_results: int = 100,
        diagnostics: list[dict[str, Any]] | None = None,
        primary_country: str | None = None,
        partial_results: dict[str, list[dict[str, Any]]] | None = None,
    ) -> dict[str, list[dict[str, Any]]]:
        if not countries:
            countries = list(COUNTRY_INFO)

        valid_countries = resolve_country_codes(countries, primary_country)
        if not valid_countries:
            logger.warning("Brak prawidłowych kodów krajów: %s", countries)
            return {}

        if self._backend == "unavailable":
            if diagnostics is not None:
                diagnostics.append({"provider": "discovery", "status": "provider_not_configured", "results": 0})
            return {country: [] for country in valid_countries}

        per_country = max(1, min(max_results, 100))

        grouped = partial_results if partial_results is not None else {}

        async def collect_country(cc: str) -> None:
            pause = self.browser_pause_status() if self._backend == 'playwright' else {'paused': False}
            if pause['paused']:
                grouped[cc] = []
                if diagnostics is not None:
                    diagnostics.append({'provider': self._backend, 'country': cc, 'status': self.paused_status(),
                                        'results': 0, 'retry_after_seconds': pause['retry_after_seconds']})
                return
            try:
                result = await self._search_country(query, cc, per_country)
            except asyncio.CancelledError:
                raise
            except Exception as error:
                reason = self.failure_reason(error)
                if reason == 'captcha_paused':
                    grouped[cc] = []
                    if diagnostics is not None:
                        diagnostics.append({'provider': self._backend, 'country': cc, 'status': self.paused_status(), 'results': 0,
                                            'retry_after_seconds': self.browser_pause_status()['retry_after_seconds']})
                    return
                if self._backend == 'playwright' and reason in ('captcha', 'verification_required', 'rate_limited', 'session_unreadable'):
                    self.pause_browser(reason, cc)
                logger.warning("Wyszukiwanie przez %s dla kraju %s nie powiodło się: %s", self._backend, cc, reason)
                if diagnostics is not None:
                    diagnostics.append({"provider": self._backend, "country": cc, "status": reason, "results": 0})
                grouped[cc] = []
            else:
                grouped[cc] = result
                if diagnostics is not None:
                    diagnostics.append({"provider": self._backend, "country": cc, "status": "ok", "results": len(result)})

        # Finish the primary market before starting the bounded foreign batch.
        remaining = list(valid_countries)
        if primary_country and primary_country.strip().upper() in remaining:
            first = primary_country.strip().upper()
            remaining.remove(first)
            await collect_country(first)
        elif self._backend == 'playwright' and remaining:
            # A saved operator session is the best first probe. This does not
            # remove any requested market or override an explicit priority.
            from backend.google_session import GoogleSessionStore
            store = GoogleSessionStore(settings.BROWSER_STATE_DIR)
            remaining.sort(key=lambda cc: (0 if store.load(cc) else 1 if store.diagnostics(cc)['status'] in ('permission_denied', 'invalid_format', 'read_error') else 2))
            await collect_country(remaining.pop(0))
        await asyncio.gather(*(collect_country(cc) for cc in remaining))
        return {cc: grouped.get(cc, []) for cc in valid_countries}

    @staticmethod
    def failure_reason(error: BaseException) -> str:
        from backend.scraper.google_shopping import CaptchaError, RateLimitError, VerificationRequiredError, SessionStateError
        if isinstance(error, SerpApiQuotaError):
            return str(error)
        if isinstance(error, SessionStateError):
            return 'session_unreadable'
        if isinstance(error, BrowserPausedError):
            return 'captcha_paused'
        if isinstance(error, CaptchaError):
            return "captcha"
        if isinstance(error, VerificationRequiredError):
            return "verification_required"
        if isinstance(error, (TimeoutError, httpx.TimeoutException)):
            return "timeout"
        if isinstance(error, RateLimitError) or (isinstance(error, httpx.HTTPStatusError) and error.response.status_code == 429):
            return "rate_limited"
        if isinstance(error, httpx.HTTPStatusError) and error.response.status_code in (401, 403):
            return "provider_access_denied"
        return "provider_error"

    async def _search_country(
        self,
        query: str,
        country_code: str,
        max_results: int,
    ) -> list[dict[str, Any]]:
        """Search a single country using the configured backend."""
        async with self._semaphore, asyncio.timeout(settings.COUNTRY_TIMEOUT):
            if self._backend == 'playwright' and self.browser_pause_status()['paused']:
                raise BrowserPausedError('Aktywna przerwa po blokadzie Google Shopping.')
            logger.info(
                "Wyszukiwanie [%s]: zapytanie=%r, kraj=%s, limit=%d",
                self._backend, query, country_code, max_results,
            )

            if self._backend == "serpapi":
                raw_results = await self._search_serpapi(query, country_code, max_results)
            else:
                raw_results = await self._search_playwright(query, country_code, max_results)

        # Tag each result with reputable-store info
        tagged: list[dict[str, Any]] = []
        for item in raw_results:
            domain = item.get("store_domain", "")
            store_name = item.get("store_name", "")
            reputable = is_reputable_store(domain, country_code)
            # A provider may return a Google link with the merchant name.
            if not reputable and store_name:
                reputable = is_reputable_store_by_name(store_name, country_code)
                if reputable and (not domain or domain == "google.com"):
                    found_domain = find_domain_by_store_name(store_name)
                    if found_domain:
                        item["store_domain"] = found_domain
            item["is_reputable"] = reputable
            tagged.append(item)

        logger.info(
            "Znaleziono %d wyników dla kraju %s (od zaufanych sklepów: %d)",
            len(tagged), country_code,
            sum(1 for r in tagged if r["is_reputable"]),
        )
        return tagged

    # ── Structured search (v1 API) ────────────────────────────────────────────

    @staticmethod
    def build_search_queries(
        *,
        query: str | None = None,
        upc: str | None = None,
        part_number: str | None = None,
        sku: str | None = None,
        brand: str | None = None,
        model: str | None = None,
    ) -> list[str]:
        """Build a prioritized list of search queries from structured fields.

        Returns queries in cascade order - caller should try each until results
        are found. UPC/EAN is the most precise, then MPN, then brand+model,
        then free-text fallback.
        """
        queries: list[str] = []

        if upc:
            queries.append(upc)

        if part_number:
            prefix = f"{brand} " if brand else ""
            queries.append(f"{prefix}{part_number}")

        if brand and model:
            queries.append(f"{brand} {model}")
        elif model:
            queries.append(model)

        if query:
            queries.append(query)

        # Deduplicate while preserving order
        seen: set[str] = set()
        unique: list[str] = []
        for q in queries:
            q_lower = q.strip().lower()
            if q_lower not in seen:
                seen.add(q_lower)
                unique.append(q.strip())
        return unique

    @staticmethod
    def filter_results(
        results: list[dict[str, Any]],
        *,
        brand: str | None = None,
        model: str | None = None,
        condition: str | None = None,
    ) -> list[dict[str, Any]]:
        """Post-filter search results by brand, model, and/or condition."""
        filtered = results

        if brand:
            brand_lower = brand.lower()
            filtered = [
                r for r in filtered
                if brand_lower in (r.get("title") or "").lower()
                or brand_lower in (r.get("store_name") or "").lower()
            ]

        if model:
            model_lower = model.lower()
            # For model matching, normalize whitespace and allow flexible matching
            model_tokens = model_lower.split()
            filtered = [
                r for r in filtered
                if all(tok in (r.get("title") or "").lower() for tok in model_tokens)
            ]

        if condition and condition != "any":
            cond_lower = condition.lower()
            filtered = [
                r for r in filtered
                if (r.get("condition") or "").lower() == cond_lower
                # Keep results with no condition info if filtering for "new"
                # (most listings without explicit condition are new)
                or (cond_lower == "new" and not r.get("condition"))
            ]

        return filtered

    async def structured_search(
        self,
        *,
        query: str | None = None,
        upc: str | None = None,
        part_number: str | None = None,
        sku: str | None = None,
        brand: str | None = None,
        model: str | None = None,
        condition: str | None = None,
        countries: list[str],
        max_results: int = 100,
        diagnostics: list[dict[str, Any]] | None = None,
        primary_country: str | None = None,
        partial_results: dict[str, list[dict[str, Any]]] | None = None,
    ) -> dict[str, list[dict[str, Any]]]:
        """Search with structured identifiers and cascading fallback.

        Tries each query in priority order (UPC → MPN → brand+model → free text)
        and returns the first set that yields results after filtering.
        """
        search_queries = self.build_search_queries(
            query=query, upc=upc, part_number=part_number,
            sku=sku, brand=brand, model=model,
        )

        if not search_queries:
            logger.warning("Nie podano frazy wyszukiwania")
            return {}

        for i, q in enumerate(search_queries):
            logger.info(
                "Próba wyszukiwania %d/%d: zapytanie=%r",
                i + 1, len(search_queries), q,
            )
            if partial_results is not None:
                partial_results.clear()
            grouped = await self.search(
                query=q, countries=countries, max_results=max_results,
                diagnostics=diagnostics, primary_country=primary_country, partial_results=partial_results,
            )
            if self._backend == "unavailable":
                return grouped

            # Apply post-filters
            filtered_grouped: dict[str, list[dict[str, Any]]] = {}
            total_filtered = 0
            for cc, items in grouped.items():
                filtered = self.filter_results(
                    items, brand=brand, model=model, condition=condition,
                )
                filtered_grouped[cc] = filtered
                total_filtered += len(filtered)

            if total_filtered > 0:
                logger.info(
                    "Wyszukiwanie zakończone powodzeniem w próbie %d: zapytanie=%r, liczba wyników po filtrowaniu: %d",
                    i + 1, q, total_filtered,
                )
                return filtered_grouped

            logger.info(
                "Próba %d: brak wyników po filtrowaniu; przejście do kolejnego zapytania",
                i + 1,
            )

        # A failed identifier match must not return unrelated products.
        logger.warning("Wyczerpano warianty wyszukiwania bez znalezienia dopasowania")
        return {cc: [] for cc in countries}

    @staticmethod
    async def _read_serpapi_allowance(client: httpx.AsyncClient) -> dict:
        response = await client.get("account.json", params={"api_key": settings.SERPAPI_KEY})
        response.raise_for_status()
        account = response.json()
        if not isinstance(account, dict):
            raise SerpApiQuotaError("requires_free_plan")

        price = account.get("plan_monthly_price")
        allowance = account.get("searches_per_month")
        remaining = account.get("plan_searches_left")
        renewal = account.get("plan_renewal_date")
        extra = account.get("extra_credits")
        if (
            type(price) not in (int, float) or price != 0
            or type(allowance) is not int or allowance <= 0
            or not isinstance(renewal, str) or not renewal
            or type(extra) is not int or extra != 0
            or type(remaining) is not int or remaining > allowance
        ):
            raise SerpApiQuotaError("requires_free_plan")

        return {
            "limit": allowance, "remaining": max(0, remaining),
            "renewal_date": date.fromisoformat(renewal).isoformat(),
        }

    async def serpapi_status(self) -> dict:
        if not settings.SERPAPI_KEY:
            return {"status": "not_configured"}
        try:
            async with httpx.AsyncClient(
                timeout=min(settings.REQUEST_TIMEOUT, 3), base_url=str(settings.SERPAPI_BASE_URL),
            ) as client:
                allowance = await self._read_serpapi_allowance(client)
        except (SerpApiQuotaError, httpx.HTTPError, ValueError) as error:
            reason = self.failure_reason(error)
            logger.warning("Nie udało się potwierdzić dostępności planu SerpApi (%s).", reason)
            return {"status": reason}

        return {"status": "ok" if allowance["remaining"] else "quota_exhausted", **allowance}

    async def _search_serpapi(self, query: str, country_code: str, max_results: int) -> list[dict[str, Any]]:
        """Check the account allowance before submitting each Shopping search."""
        params = {
            "engine": "google_shopping",
            "q": query,
            "gl": country_code.lower(),
            "hl": COUNTRY_INFO[country_code]["hl"],
            "num": min(max_results, 100),
            "api_key": settings.SERPAPI_KEY,
        }
        async with self._serpapi_lock, httpx.AsyncClient(
            timeout=settings.REQUEST_TIMEOUT, base_url=str(settings.SERPAPI_BASE_URL),
        ) as client:
            allowance = await self._read_serpapi_allowance(client)
            if allowance["remaining"] <= 0:
                raise SerpApiQuotaError("quota_exhausted")

            resp = await client.get("search.json", params=params)
            resp.raise_for_status()
            data = resp.json()

        results = []
        for item in data.get("shopping_results", []):
            price = item.get("extracted_price")
            link = item.get("link")
            from urllib.parse import urlparse
            domain = urlparse(link).hostname.removeprefix("www.") if link else None
            results.append({
                "title": item.get("title"),
                "price": price,
                "currency": item.get("currency") or COUNTRY_INFO[country_code]["currency"],
                "original_price": item.get("extracted_old_price"),
                "store_name": item.get("source"),
                "store_link": link,
                "store_domain": domain,
                "product_link": link,
                "image_url": item.get("thumbnail"),
                "shipping": item.get("delivery"),
                "condition": item.get("second_hand_condition"),
                "rating": item.get("rating"),
                "review_count": item.get("reviews"),
            })
        return results

    @staticmethod
    async def _search_playwright(query: str, country_code: str, max_results: int) -> list[dict[str, Any]]:
        from backend.scraper.google_shopping import GoogleShoppingScraper
        scraper = GoogleShoppingScraper()
        return await scraper.search(query, country_code, max_results)
