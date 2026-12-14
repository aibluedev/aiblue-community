#!/usr/bin/env python3
"""Build an unsigned, local-only Community source bundle from one Git commit.

This is an installation-test input, not signed release provenance or a public
distribution. It never reads the checkout's ignored environment, storage or
dependencies, and it refuses tracked symlinks in the selected source paths.
"""
import argparse
import gzip
import hashlib
import importlib.util
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import subprocess
import tarfile
import tempfile

import community_boundary

ROOT = Path(__file__).resolve().parent.parent
SOURCE = re.compile(r'[0-9a-f]{40}\Z')
DIRECTORIES = ('app/', 'bootstrap/', 'config/', 'contracts/', 'database/', 'lang/',
               'public/', 'resources/', 'routes/', 'tests/')
ROOT_FILES = {'LICENSE', 'NOTICE', '.dockerignore', '.editorconfig', '.env.example', '.gitattributes',
              '.gitignore', '.npmrc', 'README.md', 'artisan', 'components.json',
              'compose.yaml', 'composer.json', 'composer.lock', 'package.json',
              'package-lock.json', 'phpstan.neon', 'phpunit.xml', 'pint.json',
              'pnpm-workspace.yaml', 'tsconfig.json', 'vite.config.ts'}
DOCUMENTS = {'docs/licensing/SCOPE.md', 'public/third-party-notices.txt', 'docs/community-install.md', 'docs/community-ubuntu-install.md', 'docs/community-legal-privacy.md',
             'docs/language-packs.md', 'docs/provenance/NOTICE.md',
             'docs/provenance/PARSER.md', 'docs/provenance/WEBSITES.md',
             'docs/provenance/dependencies.json', 'docs/provenance/installed-checksums.json',
             'docs/provenance/starter-composer.json'}
SCRIPTS = {'community_compatibility.py', 'community_upgrade.py', 'community_upgrade_docker.py', 'test_community_compatibility.py', 'test_community_upgrade.py', 'test_community_upgrade_docker.py', 'test_community_licensing.py', 'backup-crypt.php', 'configure-community.py', 'communityctl.py', 'pilot_provenance.py', 'provenance.py', 'community_package_provenance.py', 'build_community_install_bundle.py', 'test_community_package_provenance.py', 'test_community_install_bundle.py', 'test_community_coordinator.py', 'test_community_bootstrap.py', 'test_community_setup_descriptor.py', 'build_community_test_bundle.py', 'check.sh',
           'check_contracts.py', 'community-boundary.php', 'community_boundary.py',
           'configure-local.py', 'export-framework-language.php', 'installer-localization.py',
           'inventory.php', 'localization-catalog.mjs', 'release-inventory.php',
           'requirements-contracts.txt', 'scan-secrets.py', 'test_community_test_bundle.py',
           'test_community_test_compose.py'}
REQUIRED_PATHS = {'app/Providers/AppServiceProvider.php', 'lang/catalogs/packs.json',
                  'docker/compose.community-test.yaml', 'docker/php/Dockerfile',
                  'docker/nginx/default.conf', 'docker/postgres/init.sh',
                  'docker/parser/Dockerfile', 'docker/parser/Dockerfile.word',
                  'docker/parser/pdf_security.py', 'docker/parser/requirements.txt',
                  'docker/audio/Dockerfile', 'docker/websites/Dockerfile'}
KNOWN_PRIVATE_RUNTIME_SHA256 = {
    '6b0db69039b24e292e14109268f22f2e232edb09fbab6e2c820d01499266d8df',
    'dc627ae2b06fde7e74c4e688e35f3bbba8d44a989af3503ebada5d28b934b2dc',
}
MIN_FREE_BYTES = 4 * 1024**3


def selected(name):
    path = PurePosixPath(name)
    if name in ROOT_FILES or name in DOCUMENTS:
        return True
    if name.startswith('scripts/'):
        return len(path.parts) == 2 and path.name in SCRIPTS
    if name.startswith('docker/'):
        return name == 'docker/compose.community-test.yaml' or (len(path.parts) == 3 and path.parts[1] == 'production' and path.name in {'Dockerfile', 'compose.community.yaml', 'compose.community-setup.yaml', 'Caddyfile.community', 'nginx.community.conf', 'init-postgres.sh', 'pool.conf', 'nginx.conf'}) or (len(path.parts) > 1 and path.parts[1] in {'php', 'nginx', 'postgres', 'parser', 'audio', 'websites'})
    if name.startswith('storage/'):
        return path.name == '.gitignore'
    return name.startswith(DIRECTORIES)


def files_for_commit(root, source):
    if not SOURCE.fullmatch(source):
        raise ValueError('A full 40-character Git commit is required')
    kind = subprocess.check_output(['git', 'cat-file', '-t', source], cwd=root, text=True).strip()
    if kind != 'commit':
        raise ValueError('Source must identify a Git commit')
    raw = subprocess.check_output(['git', 'ls-tree', '-r', '-z', '--full-tree', source], cwd=root)
    names = []
    for record in raw.split(b'\0'):
        if not record:
            continue
        info, path = record.split(b'\t', 1)
        mode, kind, _object_id = info.decode('ascii').split(' ')
        name = path.decode('utf-8', errors='strict')
        if not selected(name):
            continue
        community_boundary.check_name(name)
        if mode not in {'100644', '100755'} or kind != 'blob':
            raise ValueError('Selected source contains a symlink or non-regular entry: ' + name)
        names.append(name)
    required = ROOT_FILES | DOCUMENTS | REQUIRED_PATHS | {'scripts/' + name for name in SCRIPTS}
    if not required.issubset(names):
        raise ValueError('Required Community installation inputs are missing from this commit')
    return names


def check_bundle(path, source):
    community_boundary.check_archive(path)
    spec = importlib.util.spec_from_file_location('secret_scan', ROOT / 'scripts/scan-secrets.py')
    secret_scan = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(secret_scan)
    if secret_scan.scan_archive(path):
        raise ValueError('Potential secret detected in selected source')
    count = 0
    with tarfile.open(path, 'r:gz') as archive:
        if archive.pax_headers.get('comment') != source:
            raise ValueError('Archive source identity mismatch')
        for member in archive:
            if member.isfile():
                with archive.extractfile(member) as stream:
                    if hashlib.sha256(stream.read()).hexdigest() in KNOWN_PRIVATE_RUNTIME_SHA256:
                        raise ValueError('A known private runtime is present in the source bundle')
                count += 1
    return count


def build(root, source, destination):
    root, destination = Path(root).resolve(), Path(destination).absolute()
    if not destination.name.endswith('.tar.gz'):
        raise ValueError('Output must be a .tar.gz file')
    manifest = destination.with_name(destination.name + '.manifest.json')
    if destination.exists() or destination.is_symlink() or manifest.exists() or manifest.is_symlink():
        raise FileExistsError('Refusing to overwrite an existing bundle or manifest')
    if not destination.parent.is_dir() or destination.parent.is_symlink():
        raise ValueError('Output directory must already exist and not be a symlink')
    if shutil.disk_usage(destination.parent).free < MIN_FREE_BYTES:
        raise ValueError('Less than 4 GiB free; do not build the test bundle')
    names = files_for_commit(root, source)
    with tempfile.TemporaryDirectory(prefix='aiblue-community-bundle-', dir=destination.parent) as directory:
        temporary = Path(directory) / 'source.tar.gz'
        with temporary.open('xb') as target, gzip.GzipFile(filename='', mode='wb', fileobj=target, mtime=0) as zipped, tempfile.TemporaryFile() as errors:
            with subprocess.Popen(['git', 'archive', '--format=tar', source, '--', *names], cwd=root, stdout=subprocess.PIPE, stderr=errors) as process:
                with process.stdout as stream:
                    shutil.copyfileobj(stream, zipped)
                if process.wait() != 0:
                    errors.seek(0)
                    raise RuntimeError('Git archive failed: ' + errors.read(300).decode('utf-8', errors='replace'))
        count = check_bundle(temporary, source)
        digest = hashlib.sha256(temporary.read_bytes()).hexdigest()
        size = temporary.stat().st_size
        temporary.chmod(0o600)
        os.link(temporary, destination)  # atomic, fails rather than overwriting
        receipt = {'schema': 'aiblue.community.test-source.v1', 'source_commit': source,
                   'archive': destination.name, 'sha256': digest, 'bytes': size,
                   'files': count, 'signed': False, 'purpose': 'isolated local installation test only',
                   'private_core_included': False, 'production_release': False}
        fd = os.open(manifest, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(fd, 'w', encoding='utf-8') as out:
            json.dump(receipt, out, indent=4, sort_keys=True)
            out.write('\n')
    return receipt


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--source', required=True, help='Full source commit SHA')
    parser.add_argument('--output', required=True, type=Path, help='New private .tar.gz path')
    args = parser.parse_args()
    print(json.dumps(build(ROOT, args.source, args.output), indent=2, sort_keys=True))
