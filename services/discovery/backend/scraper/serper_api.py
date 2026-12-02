"""Google Shopping search via Serper.dev API.

Serper.dev provides a clean JSON API for Google Shopping results.
Free tier includes 2,500 searches. Set SERPER_API_KEY in .env.
"""

from __future__ import annotations

import logging
from typing import Any

import httpx

from backend.config import settings
from backend.countries import load_countries
from backend.scraper.parser import _parse_price

logger = logging.getLogger(__name__)

_SERPER_URL = "https://google.serper.dev/shopping"

# Map country codes to Serper gl/hl params
_COUNTRY_CONFIG = {cc: {"gl": info["gl"], "hl": info["hl"]} for cc, info in load_countries().items()}

_COUNTRY_CURRENCY = {cc: info["currency"] for cc, info in load_countries().items()}


def _extract_domain(url: str | None) -> str | None:
    if not url:
        return None
    try:
        from urllib.parse import urlparse
        host = urlparse(url).hostname or ""
        return host.removeprefix("www.") or None
    except Exception:
        return None


async def serper_shopping_search(
    query: str,
    country_code: str,
    num_results: int = 40,
) -> list[dict[str, Any]]:
    """Search Google Shopping via Serper.dev API.

    Returns list of product dicts in the same format as the Playwright scraper.
    """
    api_key = settings.SERPER_API_KEY
    if not api_key:
        raise ValueError("SERPER_API_KEY not configured")

    cc = country_code.upper()
    config = _COUNTRY_CONFIG[cc]
    currency = _COUNTRY_CURRENCY[cc]

    payload = {
        "q": query,
        "gl": config["gl"],
        "hl": config["hl"],
        "num": min(num_results, 100),
    }

    headers = {
        "X-API-KEY": api_key,
        "Content-Type": "application/json",
    }

    logger.info("Wyszukiwanie przez API Serper: zapytanie=%r, kraj=%s", query, cc)

    async with httpx.AsyncClient(timeout=settings.REQUEST_TIMEOUT) as client:
        resp = await client.post(_SERPER_URL, json=payload, headers=headers)
        resp.raise_for_status()
        data = resp.json()

    shopping_results = data.get("shopping", [])
    logger.info("Serper zwrócił %d ofert produktów", len(shopping_results))

    results: list[dict[str, Any]] = []
    for item in shopping_results:
        price, _ = _parse_price(str(item.get("price") or ""), cc)

        link = item.get("link")

        results.append({
            "title": item.get("title"),
            "price": price,
            "currency": currency,
            "original_price": None,
            "store_name": item.get("source"),
            "store_link": link,
            "store_domain": _extract_domain(link),
            "product_link": link,
            "image_url": item.get("imageUrl") or item.get("thumbnail"),
            "shipping": item.get("delivery"),
            "condition": item.get("condition"),
            "rating": item.get("rating"),
            "review_count": item.get("ratingCount"),
        })

    return results
