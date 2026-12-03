"""Keep Chrome's sandbox enabled for the unprivileged Cenowiec browser process.

SeleniumBase unconditionally adds --no-sandbox on Linux. Apply one checked local
change at build time; a changed upstream implementation must be reviewed again.
"""
from pathlib import Path
import inspect
from seleniumbase.core import browser_launcher

path = Path(inspect.getsourcefile(browser_launcher))
source = path.read_text(encoding='utf-8')
original = '''    if (
        IS_LINUX
        or (IS_MAC and not is_uc)
    ):
        chrome_options.add_argument("--no-sandbox")'''
replacement = '''    if (
        (IS_LINUX and os.environ.get("BROWSER_SANDBOX", "true").lower() != "true")
        or (IS_MAC and not is_uc)
    ):
        chrome_options.add_argument("--no-sandbox")'''
if source.count(original) != 1:
    raise SystemExit('Zmieniono kod SeleniumBase. Sprawdź ponownie lokalną poprawkę włączającą sandbox Chrome.')
path.write_text(source.replace(original, replacement), encoding='utf-8')
