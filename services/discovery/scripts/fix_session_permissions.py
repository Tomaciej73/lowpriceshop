"""Assign only configured Google session files to the discovery image's account."""
from __future__ import annotations

import argparse
import os
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from backend.config import settings
from backend.google_session import GoogleSessionStore

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--country', required=True)
    args = parser.parse_args()
    store = GoogleSessionStore(settings.BROWSER_STATE_DIR)
    path = store.path(args.country.upper())
    if path is None or not path.exists():
        parser.error('Brak pliku sesji dla wybranego kraju w skonfigurowanym katalogu.')
    if path.is_symlink() or path.parent.is_symlink():
        parser.error('Plik i katalog sesji muszą być zwykłymi ścieżkami.')
    if store.load(args.country.upper()) is None:
        parser.error('Plik nie jest prawidłowym profilem sesji Google dla wybranego kraju.')
    if os.geteuid() != 0:
        parser.error('Uruchom to polecenie przez docker compose exec --user root discovery.')
    account = Path(os.environ['HOME']).stat()
    for target, mode in ((path.parent, 0o700), (path, 0o600)):
        os.chown(target, account.st_uid, account.st_gid)
        os.chmod(target, mode)
    print('Ustawiono prywatne uprawnienia katalogu i pliku sesji dla konta usługi discovery.')
    return 0

if __name__ == '__main__':
    raise SystemExit(main())
