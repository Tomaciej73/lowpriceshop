"""Run once as container root when upgrading a session directory from the old image."""
import os
from pathlib import Path
import pwd

root = Path(os.environ['BROWSER_STATE_DIR'])
if not root.is_absolute() or root.is_symlink():
    raise SystemExit('Katalog sesji musi być bezwzględnym katalogiem montowania, bez dowiązania.')
user = pwd.getpwnam('discovery')
root.mkdir(parents=True, exist_ok=True)
for current, directories, files in os.walk(root, followlinks=False):
    for path in [Path(current), *(Path(current) / name for name in files)]:
        if path.is_symlink():
            continue
        os.chown(path, user.pw_uid, user.pw_gid, follow_symlinks=False)
        path.chmod(0o700 if path.is_dir() else 0o600)
print('Przygotowano uprawnienia prywatnego katalogu sesji Google dla procesu discovery.')
