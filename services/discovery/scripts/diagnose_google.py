"""Show session/provider metadata. Does not send a Google search or expose cookies."""
from __future__ import annotations

import argparse
import json
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from backend.config import settings
from backend.countries import resolve_country_codes
from backend.stores.registry import COUNTRY_INFO
from backend.google_session import GoogleSessionStore
from backend.services.search import SearchService

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--country', help='Kod kraju, np. PL; domyślnie kraje z konfiguracji')
    args = parser.parse_args()
    countries = resolve_country_codes([args.country] if args.country else list(COUNTRY_INFO))
    store = GoogleSessionStore(settings.BROWSER_STATE_DIR)
    result = {'provider': SearchService._detect_backend(), 'browser_channel': settings.BROWSER_CHANNEL,
              'countries': countries,
              'sessions': [store.diagnostics(country) for country in countries],
              'note': 'Zapis cookies nie wyłącza CAPTCHA. Ręczne potwierdzenie najlepiej wykonać z tego samego wyjścia sieciowego co discovery. Google nadal może wymagać kolejnej weryfikacji.'}
    print(json.dumps(result, indent=2, ensure_ascii=False))
    return 0

if __name__ == '__main__':
    raise SystemExit(main())
