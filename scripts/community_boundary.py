"""Fail closed if a Community source/build context includes deployable private Core data."""
import argparse
import json
import re
from pathlib import Path, PurePosixPath
import tarfile

FORBIDDEN_DIRS = {'commercial', 'private-packages', 'core-licenses', 'license-proofs', 'core-private'}
RUNTIME_ROOTS = ('app', 'bootstrap', 'config', 'database', 'lang', 'routes', 'resources', 'public', 'docker')
PRIVATE_CASTIA_ADAPTER = re.compile(
    rb'\bCastiaInstitutionalBridge\b|\b(?:AiBlue\\+Castia\\+Contracts\\+)?'
    rb'Institutional(?:NativePolicy|Runtime|Source)V1\b', re.IGNORECASE)
FORBIDDEN_FILES = {'runtime-candidate.md', 'pilot-authorization.json', 'pilot-evaluation-authorization.json', 'owner-evaluation-authorization.json'}

def check_name(name):
    path = PurePosixPath(name)
    if path.is_absolute() or '..' in path.parts or set(path.parts) & FORBIDDEN_DIRS or path.name in FORBIDDEN_FILES:
        raise ValueError('Community context contains a forbidden private runtime path: ' + name)

def check_bytes(name, data):
    check_name(name)
    if PurePosixPath(name).name == 'manifest.json':
        try:
            value = json.loads(data)
        except (ValueError, UnicodeError):
            return
        if isinstance(value, dict) and value.get('activation') in ['licensed', 'evaluation'] and value.get('release_status') in ['licensed_release', 'evaluation_candidate']:
            raise ValueError('Community context contains a private Core package manifest')
    # The signed extension owns these symbols. The Community host exposes only
    # the generic provider and scoped execution contracts.
    if name.split('/', 1)[0] in RUNTIME_ROOTS and name.lower().endswith('.php'):
        if PurePosixPath(name).stem.casefold() == 'castiainstitutionalbridge' or PRIVATE_CASTIA_ADAPTER.search(data):
            raise ValueError('CASTIA institutional runtime is forbidden in Community: ' + name)
    if name.startswith('database/seeders/') and any(token in data for token in [b'CoreRuntime', b'CoreEntitlements', b'ai_core_entitlements', b'ai_core_bindings']):
        raise ValueError('Community seed cannot provision Core rights or bindings')

def check_archive(path):
    with tarfile.open(path, 'r:*') as source:
        for member in source:
            check_name(member.name)
            if member.issym() or member.islnk():
                raise ValueError('Community context cannot include symlinks to private inputs')
            if member.isfile():
                stream = source.extractfile(member)
                check_bytes(member.name, stream.read())

def check_root(root):
    # Fixed product inputs; never traverse installed dependencies, private mounts or owner storage.
    for folder in RUNTIME_ROOTS:
        for path in (root / folder).rglob('*'):
            if path.is_symlink():
                raise ValueError('Symlink in Community product input')
            if path.is_file():
                check_bytes(path.relative_to(root).as_posix(), path.read_bytes())

if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--archive', type=Path)
    parser.add_argument('--root', type=Path)
    args = parser.parse_args()
    if args.archive: check_archive(args.archive)
    else: check_root(args.root or Path.cwd())
    print('Community boundary: no deployable private Core package, license proof or Core seed found.')
