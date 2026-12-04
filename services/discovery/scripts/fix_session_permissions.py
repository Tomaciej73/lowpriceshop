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
    scope = parser.add_mutually_exclusive_group(required=True)
    scope.add_argument('--country')
    scope.add_argument('--all', action='store_true', help='Napraw katalog i prawidłowe profile obsługiwanych krajów')
    parser.add_argument('--uid', type=int, help='UID konta usługi; domyślnie właściciel kodu w obrazie')
    parser.add_argument('--gid', type=int, help='GID konta usługi; domyślnie grupa kodu w obrazie')
    args = parser.parse_args()
    store = GoogleSessionStore(settings.BROWSER_STATE_DIR)
    if os.geteuid() != 0:
        parser.error('Uruchom to polecenie przez docker compose exec --user root discovery.')
    code = Path(__file__).stat()
    uid = args.uid if args.uid is not None else code.st_uid
    gid = args.gid if args.gid is not None else code.st_gid
    if uid <= 0 or gid < 0:
        parser.error('Nie można ustalić konta usługi. Podaj --uid i --gid konta, na którym działa discovery.')
    if store.directory is None:
        parser.error('Nie skonfigurowano katalogu sesji Google.')
    directory = store.directory
    if directory.is_symlink() or directory.resolve() in Path(__file__).resolve().parents:
        parser.error('Katalog sesji musi być osobnym zwykłym katalogiem.')
    if args.all:
        from backend.countries import load_countries
        directory.mkdir(parents=True, exist_ok=True)
        os.chown(directory, uid, gid)
        os.chmod(directory, 0o700)
        fixed = 0
        for country in load_countries():
            path = store.path(country)
            if path.exists() and not path.is_symlink() and store.load(country) is not None:
                os.chown(path, uid, gid)
                os.chmod(path, 0o600)
                fixed += 1
        print(f'Ustawiono prywatne uprawnienia katalogu i {fixed} prawidłowych profili dla UID={uid}, GID={gid}.')
        return 0
    path = store.path(args.country.upper())
    if path is None or not path.exists():
        parser.error('Brak pliku sesji dla wybranego kraju w skonfigurowanym katalogu.')
    if path.is_symlink() or path.parent.is_symlink():
        parser.error('Plik i katalog sesji muszą być zwykłymi ścieżkami.')
    if store.load(args.country.upper()) is None:
        parser.error('Plik nie jest prawidłowym profilem sesji Google dla wybranego kraju.')
    for target, mode in ((path.parent, 0o700), (path, 0o600)):
        os.chown(target, uid, gid)
        os.chmod(target, mode)
    print('Ustawiono prywatne uprawnienia katalogu i pliku sesji dla konta usługi discovery.')
    return 0

if __name__ == '__main__':
    raise SystemExit(main())
