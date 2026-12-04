"""Pobierz przypięte axe-core z npm, sprawdzając integralność SHA-512."""
import argparse
import base64
import hashlib
import io
import json
from pathlib import Path
import tarfile
from urllib.request import urlopen

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--metadata-url', required=True, help='HTTPS URL metadanych wybranej wersji axe-core w npm')
parser.add_argument('--output', type=Path, required=True)
args = parser.parse_args()
if not args.metadata_url.startswith('https://'):
    parser.error('Wymagany jest HTTPS.')
with urlopen(args.metadata_url, timeout=30) as response:
    metadata = json.load(response)
tarball = metadata['dist']['tarball']
if not tarball.startswith('https://'):
    raise ValueError('Niezabezpieczony URL archiwum.')
with urlopen(tarball, timeout=45) as response:
    data = response.read()
digest = 'sha512-' + base64.b64encode(hashlib.sha512(data).digest()).decode()
if metadata['dist']['integrity'] != digest:
    raise ValueError('Nie zgadza się integralność archiwum npm.')
args.output.mkdir(parents=True, exist_ok=True)
with tarfile.open(fileobj=io.BytesIO(data), mode='r:gz') as archive:
    for name in ('axe.min.js', 'LICENSE'):
        member = archive.extractfile('package/' + name)
        if member is None:
            raise ValueError('Brak pliku ' + name)
        (args.output / name).write_bytes(member.read())
(args.output / 'metadata.json').write_text(json.dumps({'version': metadata['version'], 'integrity': digest}, indent=2), encoding='utf-8')
print('Zainstalowano axe-core', metadata['version'], 'po weryfikacji integralności.')
