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
