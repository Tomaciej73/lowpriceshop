"""Country metadata loaded from a project file or an override path."""

from __future__ import annotations

import json
from pathlib import Path

from backend.config import settings


def load_countries() -> dict[str, dict[str, str]]:
    path = Path(settings.COUNTRIES_FILE) if settings.COUNTRIES_FILE else Path(__file__).resolve().parents[1] / "countries.json"
    data = json.loads(path.read_text(encoding="utf-8"))
    if not isinstance(data, dict):
        raise ValueError("COUNTRIES_FILE must contain a country object")
    return {code.upper(): info for code, info in data.items()}


def resolve_country_codes(codes: list[str], primary_country: str | None = None) -> list[str]:
    """Expand ALL from local metadata and put the configured first market first."""
    supported = load_countries()
    normalized = [code.strip().upper() for code in codes]
    if any(code not in supported and code not in ('ALL', '*') for code in normalized):
        raise ValueError('Unsupported country')
    result = list(supported) if any(code in ('ALL', '*') for code in normalized) else list(dict.fromkeys(normalized))
    if primary_country:
        primary = primary_country.strip().upper()
        if primary not in supported:
            raise ValueError('Unsupported primary country')
        if primary in result:
            result.remove(primary)
            result.insert(0, primary)
    return result
