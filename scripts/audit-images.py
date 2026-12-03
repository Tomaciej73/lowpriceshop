"""Scan the built Compose images and save OS/library reports without reading secrets into logs."""
import argparse
import json
import os
from pathlib import Path
import subprocess
import uuid

root = Path(__file__).resolve().parents[1]
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--output-dir', type=Path, default=root / 'scratch/security-reports')
args = parser.parse_args()
output = args.output_dir.resolve()
output.mkdir(parents=True, exist_ok=True)
os.chdir(root)
env = dict(line.split('=', 1) for line in (root / '.env').read_text(encoding='utf-8-sig').splitlines() if '=' in line and not line.startswith('#'))
scanner = env['SECURITY_TRIVY_IMAGE'].strip('\"').strip("'")
config = json.loads(subprocess.check_output(['docker', 'compose', 'config', '--format', 'json']))
images = {name: service['image'] for name, service in config['services'].items() if service.get('image')}
cache = config['name'] + '-security-cache-' + uuid.uuid4().hex[:12]
subprocess.run(['docker', 'volume', 'create', cache], check=True, stdout=subprocess.DEVNULL)
try:
    for service, image in images.items():
        command = ['docker', 'run', '--rm', '-v', '/var/run/docker.sock:/var/run/docker.sock:ro',
                   '-v', cache + ':/root/.cache/trivy', '-v', str(output) + ':/reports', scanner,
                   'image', '--scanners', 'vuln', '--skip-java-db-update', '--format', 'json',
                   '--output', f'/reports/{service}.json', image]
        with (output / f'{service}.log').open('w', encoding='utf-8') as log:
            subprocess.run(command, stdout=log, stderr=subprocess.STDOUT, check=True)
        result = json.loads((output / f'{service}.json').read_text(encoding='utf-8'))
        findings = [item for section in result.get('Results', []) for item in (section.get('Vulnerabilities') or [])]
        print(f"{service}: {len(findings)} dopasowań pakietów do zgłoszeń. Raport: {service}.json", flush=True)
finally:
    subprocess.run(['docker', 'volume', 'rm', cache], stdout=subprocess.DEVNULL, check=True)
