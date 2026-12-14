#!/usr/bin/env python3
"""Create local secrets once; never overwrite an existing environment."""
import argparse
import importlib.util
import base64
import os
from pathlib import Path
import secrets

root = Path(__file__).resolve().parent.parent
spec = importlib.util.spec_from_file_location('installer_localization', root / 'scripts/installer-localization.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
catalog = module.InstallerCatalog(root)
parser = argparse.ArgumentParser(description='Community setup; public language catalogs only, no database required.')
parser.add_argument('--list-locales', action='store_true', help='List enabled shipped languages without creating an environment.')
parser.add_argument('--locale', choices=list(catalog.enabled()), default=os.environ.get('AIBLUE_INSTALLER_LOCALE', 'pt_BR'))
args = parser.parse_args()
if args.list_locales:
    for code, item in catalog.enabled().items():
        print(code + ' — ' + item['native_name'])
    raise SystemExit(0)
if args.locale not in catalog.enabled():
    parser.error('language_pack_disabled')
translate = lambda text: catalog.translate(text, args.locale)
path = root / '.env'
if path.exists():
    raise SystemExit(translate('.env already exists; left unchanged'))
content = (root / '.env.example').read_text()
content += '\nAIBLUE_INSTALLER_LOCALE=' + args.locale + '\n'
content = content.replace('APP_KEY=', 'APP_KEY=base64:' + base64.b64encode(secrets.token_bytes(32)).decode())
content = content.replace('DB_PASSWORD=', 'DB_PASSWORD=' + secrets.token_hex(24))
content = content.replace('DB_MIGRATOR_PASSWORD=', 'DB_MIGRATOR_PASSWORD=' + secrets.token_hex(24))
fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
with os.fdopen(fd, 'w') as out:
    out.write(content)
print(translate('Created .env with local-only secrets'))
