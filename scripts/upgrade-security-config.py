"""Merge the reviewed release settings into the private .env without printing secrets."""
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
from urllib.parse import urlparse

root = Path(__file__).resolve().parents[1]
path = root / '.env'
template = (root / '.env.example').read_text(encoding='utf-8-sig')
text = path.read_text(encoding='utf-8-sig') if path.exists() else template

def parse(source):
    return dict(line.split('=', 1) for line in source.splitlines() if '=' in line and not line.startswith('#'))

defaults = parse(template)
values = parse(text)
updates = {key: value for key, value in defaults.items() if key not in values}
release_keys = (
    'APP_VERSION', 'PHP_IMAGE', 'NODE_IMAGE', 'PYTHON_IMAGE', 'COMPOSER_IMAGE',
    'MYSQL_IMAGE', 'DATABASE_IMAGE', 'SECURITY_TRIVY_IMAGE',
    'APP_DEBUG', 'APP_BIND_HOST',
)
updates.update({key: defaults[key] for key in release_keys})
for key in ('APP_USER_PASSWORD', 'DB_PASSWORD', 'MYSQL_ROOT_PASSWORD', 'DISCOVERY_API_KEY', 'SEARXNG_SECRET', 'SCRAPER_API_TOKEN'):
    if not values.get(key, '').strip().strip('\"').strip("'"):
        updates[key] = secrets.token_urlsafe(32)
origin = values.get('APP_URL', defaults['APP_URL']).strip('\"').strip("'").strip()
if '://' not in origin:
    environment = values.get('APP_ENV', defaults.get('APP_ENV', 'production')).strip('\"').strip("'")
    origin = ('http://' if environment in ('local', 'testing') else 'https://') + origin
    updates['APP_URL'] = origin
https = urlparse(origin).scheme.lower() == 'https'
updates['SESSION_SECURE_COOKIE'] = 'true' if https else 'false'
if values.get('TRUSTED_PROXIES', '').strip().strip('\"').strip("'") in ('', '*', 'REMOTE_ADDR'):
    updates['TRUSTED_PROXIES'] = ''

def save():
    seen = set()
    lines = []
    for line in text.splitlines():
        key = line.split('=', 1)[0]
        if key in ('UBUNTU_IMAGE', 'PLAYWRIGHT_IMAGE', 'SELENIUMBASE_VERSION'):
            continue
        lines.append(f'{key}={updates[key]}' if key in updates else line)
        seen.add(key)
    lines.extend(f'{key}={value}' for key, value in updates.items() if key not in seen)
    mode = path.stat().st_mode & 0o777 if path.exists() else 0o600
    temp = root / '.env.tmp'
    with temp.open('w', encoding='utf-8', newline='') as stream:
        stream.write('\n'.join(lines) + '\n')
    temp.chmod(mode)
    os.replace(temp, path)

save()
# A host-side reverse proxy reaches a published port through the Docker gateway.
# Inspect the existing deployment rather than embedding its address in the source.
if https and updates.get('TRUSTED_PROXIES') == '':
    docker = shutil.which('docker')
    prefix = [docker] if docker else ([shutil.which('wsl.exe'), '--exec', 'docker'] if os.name == 'nt' and shutil.which('wsl.exe') else None)
    if prefix:
        try:
            container = subprocess.check_output(prefix + ['compose', 'ps', '-q', 'app'], cwd=root, stderr=subprocess.DEVNULL, timeout=60).decode().strip()
            if container:
                networks = json.loads(subprocess.check_output(prefix + ['inspect', '--format', '{{json .NetworkSettings.Networks}}', container], cwd=root, stderr=subprocess.DEVNULL, timeout=30))
                gateways = sorted({network['Gateway'] for network in networks.values() if network.get('Gateway')})
                updates['TRUSTED_PROXIES'] = ','.join(gateways)
                save()
        except (OSError, ValueError, subprocess.SubprocessError):
            pass
    if not updates['TRUSTED_PROXIES']:
        print('HTTPS: ustaw TRUSTED_PROXIES na adres swojego reverse proxy albo uruchom skrypt ponownie po utworzeniu kontenerów.')
print('Zaktualizowano .env. Zachowano istniejące hasła, klucze i ustawienia usług. Nowe brakujące klucze zostały wygenerowane lokalnie.')
