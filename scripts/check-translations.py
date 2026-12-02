"""Check Polish translation coverage, placeholders and text encoding."""

import json
import re
from pathlib import Path


def unique_entries(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise ValueError(f"Duplicate translation key: {key}")
        result[key] = value
    return result


root = Path(__file__).resolve().parents[1]
catalog = json.loads((root / "lang/pl.json").read_text(encoding="utf-8"), object_pairs_hook=unique_entries)
literal = r"""(['"])((?:\\.|(?!\1).)*)\1"""
patterns = [
    re.compile(r"\b(?:__|trans|trans_choice)\(\s*" + literal + r"\s*(?=,|\))"),
    re.compile(r"\b(?:makeSection|makeFormHeading|makeSettingsSection)\(\s*" + literal + r"\s*(?=,|\))"),
    re.compile(r"\$(?:title|heading|navigationLabel|navigationGroup|modelLabel|pluralModelLabel)\s*=\s*" + literal + r"\s*;"),
]
plural_pattern = re.compile(r"\btrans_choice\(\s*" + literal + r"\s*,")
placeholders = re.compile(r"(?<![\w:]):[A-Za-z_][A-Za-z_0-9]*")
broken_text = re.compile(r"\ufffd|Ã.|Â.|â€|ðŸ|[\x00-\x08\x0b\x0c\x0e-\x1f\x7f-\x9f\u200b\ufeff]")
keys = set()
plural_keys = set()
encoding_errors = []
for folder in ("app", "resources/views"):
    for path in (root / folder).rglob("*.php"):
        source = path.read_text(encoding="utf-8")
        for pattern in patterns:
            keys.update(match.group(2).replace("\\'", "'").replace('\\"', '"')
                        for match in pattern.finditer(source))
        plural_keys.update(match.group(2).replace("\\'", "'").replace('\\"', '"')
                           for match in plural_pattern.finditer(source))
        if broken_text.search(source):
            encoding_errors.append(str(path.relative_to(root)))

missing = sorted(key for key in keys if key.strip() and key not in catalog and "::" not in key
                 and not (root / 'lang/pl' / (key.split('.')[0] + '.php')).is_file())
invalid_placeholders = []
invalid_plurals = []
for key, value in catalog.items():
    if not isinstance(value, str) or not value.strip():
        raise ValueError(f"Empty or invalid translation: {key}")
    if set(placeholders.findall(key)) != set(placeholders.findall(value)):
        invalid_placeholders.append(key)
    if broken_text.search(value):
        encoding_errors.append(f"lang/pl.json: {key}")
    # Polish needs singular, paucal and plural forms, unless explicit numeric
    # conditions select all counts before Laravel's language plural rules run.
    if key in plural_keys and len(value.split("|")) < 3 and not re.search(r"[\[{]\d", value):
        invalid_plurals.append(key)

print(f"Application strings: {len(keys)}; missing Polish entries: {len(missing)}")
for key in missing:
    print(key)
for title, errors in (("Invalid placeholders", invalid_placeholders), ("Incomplete Polish plural forms", invalid_plurals), ("Encoding issues", encoding_errors)):
    print(f"{title}: {len(errors)}")
    for error in errors:
        print(error)
raise SystemExit(bool(missing or invalid_placeholders or invalid_plurals or encoding_errors))
