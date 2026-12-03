"""Share the image versions in .env.example with the CI toolchain."""
import os
from pathlib import Path

root = Path(__file__).resolve().parents[1]
values = dict(line.split('=', 1) for line in (root / '.env.example').read_text(encoding='utf-8-sig').splitlines() if '=' in line and not line.startswith('#'))
output = []
for name, key in (('php', 'PHP_IMAGE'), ('node', 'NODE_IMAGE'), ('python', 'PYTHON_IMAGE')):
    output.append(f"{name}={values[key].split('@', 1)[0].rsplit(':', 1)[1].split('-', 1)[0]}")
output.append('mysql=' + values['MYSQL_IMAGE'])
with open(os.environ['GITHUB_OUTPUT'], 'a', encoding='utf-8') as stream:
    stream.write('\n'.join(output) + '\n')
