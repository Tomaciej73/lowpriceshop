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
literal = r"""(?P<quote>['"])(?P<value>(?:\\.|(?!(?P=quote)).)*)(?P=quote)"""
patterns = [
    re.compile(r"\b(?:__|trans|trans_choice|translate)\(\s*" + literal + r"\s*(?=,|\))"),
    re.compile(r"\b(?:makeSection|makeFormHeading|makeSettingsSection)\(\s*" + literal + r"\s*(?=,|\))"),
    re.compile(r"\$(?:title|heading|navigationLabel|navigationGroup|modelLabel|pluralModelLabel)\s*=\s*" + literal + r"\s*;"),
    re.compile(r"UiMessage::(?:token|entry)\(\s*" + literal + r"\s*(?=,|\))"),
]
log_pattern = re.compile(r"->(?:log|replaceLastLogEntry)\(\s*" + literal + r"\s*(?=,|\))")
plural_pattern = re.compile(r"\btrans_choice\(\s*" + literal + r"\s*,")
placeholders = re.compile(r"(?<![\w:]):[A-Za-z_][A-Za-z_0-9]*")
broken_text = re.compile(r"\ufffd|Ã.|Â.|â€|ðŸ|[\x00-\x08\x0b\x0c\x0e-\x1f\x7f-\x9f\u200b\ufeff]")
keys = set()
plural_keys = set()
encoding_errors = []
unwrapped_ui = []
ui_methods = re.compile(r"->(?:label|heading|description|helperText|hint|tooltip|emptyStateHeading|emptyStateDescription|modalHeading|modalDescription|placeholder|validationAttribute)\(\s*" + literal)
technical_labels = {'HTML', 'JSON', 'URL', 'API', 'CSS', 'PL', 'EN', 'ID', 'XML', 'SQL'}
for folder in ("app", "resources/views", "resources/js"):
    for path in (root / folder).rglob("*"):
        if not path.is_file() or path.suffix not in {'.php', '.js', '.ts'}:
            continue
        source = path.read_text(encoding="utf-8")
        active_patterns = patterns + ([log_pattern] if path.name in {'SearchService.php', 'CacheSearchResults.php'} else [])
        for pattern in active_patterns:
            keys.update(match.group('value').replace("\\'", "'").replace('\\"', '"')
                        for match in pattern.finditer(source))
        plural_keys.update(match.group('value').replace("\\'", "'").replace('\\"', '"')
                           for match in plural_pattern.finditer(source))
        if broken_text.search(source):
            encoding_errors.append(str(path.relative_to(root)))
        relative = path.relative_to(root).as_posix()
        if relative.startswith(('app/Filament/', 'app/Livewire/', 'resources/views/')) and not relative.startswith('resources/views/tests/'):
            for match in ui_methods.finditer(source):
                value = match.group('value')
                line_end = source.find('\n', match.start())
                line = source[match.start():line_end if line_end >= 0 else len(source)]
                if 'i18n: technical-example' in line or value in technical_labels or not any(c.isalpha() for c in value) or re.match(r'^https?://', value):
                    continue
                unwrapped_ui.append(f"{relative}:{source[:match.start()].count(chr(10)) + 1}: {value}")
            for match in re.finditer(r'<(h[1-6]|label|p|button|a|span|th|td|option)\b[^>]*>\s*([A-Za-z][^<>{}\n]*)\s*</\1>', source):
                if match.group(2).strip() not in technical_labels:
                    unwrapped_ui.append(f"{relative}:{source[:match.start()].count(chr(10)) + 1}: {match.group(2).strip()}")

# Parse every language catalog strictly, including catalogs not currently offered
# by the switcher, so duplicate keys cannot silently overwrite a translation.
for path in (root / 'lang').rglob('*.json'):
    json.loads(path.read_text(encoding='utf-8'), object_pairs_hook=unique_entries)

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
    if (key in plural_keys or ('|' in key and ':count' in key)) and len(value.split("|")) < 3 and not re.search(r"[\[{]\d", value):
        invalid_plurals.append(key)

print(f"Application strings: {len(keys)}; missing Polish entries: {len(missing)}")
for key in missing:
    print(key)
for title, errors in (("Invalid placeholders", invalid_placeholders), ("Incomplete Polish plural forms", invalid_plurals), ("Encoding issues", encoding_errors), ("Untranslated UI literals", unwrapped_ui)):
    print(f"{title}: {len(errors)}")
    for error in errors:
        print(error)
raise SystemExit(bool(missing or invalid_placeholders or invalid_plurals or encoding_errors or unwrapped_ui))
