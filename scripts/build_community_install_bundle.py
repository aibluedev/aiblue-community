#!/usr/bin/env python3
"""Prepare a curated unsigned installation package from an already validated native candidate.

No image build, private-key selection, signing, publication, Docker action or
provider request. Full source/check logs remain with the private parent candidate.
"""
import argparse
import gzip
import hashlib
import json
import os
from pathlib import Path
import shutil
import tarfile
import tempfile
import community_package_provenance as package
import pilot_provenance
import provenance


def source_file(source, name):
    item = source.getmember(name)
    provenance.require(item.isfile() and item.size < 5242880, 'Bounded regular installation source file required')
    return source.extractfile(item).read()


def build(parent, source_sha, destination):
    parent = parent.resolve()
    destination = destination.resolve()
    provenance.require(not destination.exists() and not destination.with_suffix(destination.suffix + '.json').exists() and not destination.with_suffix(destination.suffix + '.provenance.json').exists(), 'Refusing to replace an existing package or receipt')
    statement = pilot_provenance.inspect(parent, source_sha)
    provenance.require(set(statement['images']) == package.SERVICES, 'Exact six-image native candidate required')
    provenance.require(parent.stat().st_dev == destination.parent.stat().st_dev, 'Keep parent and output on the same private filesystem to avoid a second image-archive copy')
    image_bytes = (parent / 'pilot-images.tar.gz').stat().st_size
    required = 8 * 1024**3 + image_bytes * 11 // 10 + 64 * 1024**2
    provenance.require(shutil.disk_usage(destination.parent).free >= required, 'Insufficient space for package plus preserved operating margin; no cleanup attempted')
    with tempfile.TemporaryDirectory(prefix='.community-package-', dir=destination.parent) as name:
        root = Path(name)
        os.chmod(root, 0o700)
        with tarfile.open(parent / 'source.tar.gz', 'r:gz') as source:
            for path in package.FILES - {'pilot-images.tar.gz', 'community-installation.json'}:
                target = root / path
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes(source_file(source, path))
                target.chmod(0o755 if path.endswith('.py') else 0o644)
            locales = json.loads(source_file(source, 'lang/catalogs/packs.json'))
        # Do not duplicate the parent's large archive before the final streaming tar.
        os.link(parent / 'pilot-images.tar.gz', root / 'pilot-images.tar.gz')
        metadata = {'schema': 'aiblue.community.install.v1', 'source_sha': source_sha, 'platform': 'linux/amd64', 'images': statement['images'], 'image_archive_sha256': statement['subjects']['pilot-images.tar.gz']['sha256'], 'enabled_locales': sorted(code for code, value in locales.items() if value['enabled']), 'signed': False}
        (root / 'community-installation.json').write_text(json.dumps(metadata, sort_keys=True, indent=2) + '\n')
        attestation = package.prepare(parent, root, source_sha)
        names = sorted(package.FILES | {package.MANIFEST})
        descriptor = os.open(destination, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(descriptor, 'wb') as output:
            with gzip.GzipFile(fileobj=output, filename='', mode='wb', mtime=0, compresslevel=1) as zipped:
                with tarfile.open(fileobj=zipped, mode='w') as target:
                    for path in names:
                        file = root / path
                        info = tarfile.TarInfo(path)
                        info.size = file.stat().st_size
                        info.mode = 0o755 if path.endswith('.py') else 0o644
                        info.mtime = 0
                        with file.open('rb') as data:
                            target.addfile(info, data)
        with tarfile.open(destination, 'r:gz') as archive:
            members = archive.getmembers()
            provenance.require(sorted(item.name for item in members) == names and all(item.isfile() for item in members), 'Curated package inventory differs')
            for path, expected in attestation['subjects'].items():
                with archive.extractfile(path) as stream:
                    digest = hashlib.sha256()
                    for data in iter(lambda: stream.read(1048576), b''): digest.update(data)
                provenance.require(digest.hexdigest() == expected['sha256'], 'Package integrity check failed')
        # A public detached manifest is retained for the owner's exact-artifact review.
        manifest = destination.with_suffix(destination.suffix + '.provenance.json')
        descriptor = os.open(manifest, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(descriptor, 'wb') as output: output.write((root / package.MANIFEST).read_bytes())
    receipt = {'schema': 'aiblue.community.install-package-receipt.v1', 'source_sha': source_sha, 'platform': 'linux/amd64', 'artifact': destination.name, 'sha256': provenance.digest(destination), 'bytes': destination.stat().st_size, 'signed': False, 'parent_manifest_sha256': attestation['parent_manifest_sha256'], 'included': names, 'excludes': ['private Core', 'credentials/environment', 'pilot/customer data', 'source/test fixtures', 'development overrides', 'parent laboratory logs'], 'limitations': ['No signature accepted yet', 'Does not confer public distribution or Core license rights']}
    descriptor = os.open(destination.with_suffix(destination.suffix + '.json'), os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(descriptor, 'w') as output: json.dump(receipt, output, sort_keys=True, indent=2)
    return receipt


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--parent', type=Path, required=True)
    parser.add_argument('--source-sha', required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    print(json.dumps(build(args.parent, args.source_sha, args.output), indent=2))


if __name__ == '__main__':
    main()
