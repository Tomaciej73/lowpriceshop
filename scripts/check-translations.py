"""Check that literal application translation keys have Polish entries."""

import json
import re
from pathlib import Path


root = Path(__file__).resolve().parents[1]
catalog = json.loads((root / "lang/pl.json").read_text(encoding="utf-8"))
pattern = re.compile(r"""(?:__|trans_choice)\(\s*(['"])((?:\\.|(?!\1).)*)\1\s*(?=,|\))""")
keys = set()
for folder in ("app", "resources/views"):
    for path in (root / folder).rglob("*.php"):
        keys.update(match.group(2).replace("\\'", "'").replace('\\"', '"')
                    for match in pattern.finditer(path.read_text(encoding="utf-8", errors="replace")))

missing = sorted(key for key in keys if key not in catalog and "::" not in key)
print(f"Application strings: {len(keys)}; missing Polish entries: {len(missing)}")
for key in missing:
    print(key)
raise SystemExit(bool(missing))
