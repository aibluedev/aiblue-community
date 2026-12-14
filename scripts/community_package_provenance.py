"""Minimal install-package attestation using the existing SSH Ed25519 identity/namespace.

The parent candidate retains full checks/rebuild logs privately. Operators receive
only curated installation subjects, images and a signed digest of that parent.
This module does not select a private key, sign, publish or create Core rights.
"""
import json
from pathlib import Path, PurePosixPath
import tempfile
import tarfile
import hashlib
import provenance as legacy

MANIFEST = 'community-provenance.json'
SCHEMA = 'aiblue.community-package-provenance.v1'
SERVICES = {'runtime', 'web', 'parser', 'audio', 'word-parser', 'website-fetcher'}
# Preserve the complete previously signed inventory; this is not a minimum set.
LEGACY_FILES = frozenset({
    'scripts/community_update_agent.py', 'scripts/community_update_bridge.py',
    'scripts/community_compatibility.py', 'scripts/community_upgrade.py', 'scripts/community_upgrade_docker.py',
    'LICENSE', 'NOTICE', 'docs/licensing/SCOPE.md', 'public/third-party-notices.txt',
    'community-installation.json', 'pilot-images.tar.gz',
    'scripts/communityctl.py', 'scripts/configure-community.py',
    'scripts/community_package_provenance.py', 'scripts/provenance.py',
    'docker/production/compose.community.yaml', 'docker/production/compose.community-setup.yaml',
    'docker/production/Caddyfile.community', 'docker/production/nginx.community.conf',
    'docker/production/init-postgres.sh', 'docs/community-ubuntu-install.md',
    'docs/provenance/NOTICE.md',
})
# Host-side runtime closure for the Community coordinator, observation, preview
# and persistent inverse. Build/test tooling and edition-gated Full imports do
# not belong in the installation package. PHP siblings are read by the host.
RUNTIME_FILES = frozenset({
    'scripts/community_docker_inventory.py',
    'scripts/community_extension_payload.py',
    'scripts/community_independent_upgrade.py',
    'scripts/community_observation.py',
    'scripts/community_persistent_recovery.py',
    'scripts/community_platform_observation.py',
    'scripts/community_preservation.py',
    'scripts/community_recovery_bootstrap.py',
    'scripts/community_recovery_preflight.py',
    'scripts/community_runtime_composition.py',
    'scripts/community_update_host.py',
    'scripts/community_update_plan.py',
    'scripts/community_update_public.py',
    'scripts/community_restore_payload.php',
    'scripts/community_runtime_bootstrap.php',
})
PREVIOUS_FILES = LEGACY_FILES | RUNTIME_FILES
RECEIPT_FILES = PREVIOUS_FILES | {'scripts/community_observation_receipts.py'}
FILES = RECEIPT_FILES | {'scripts/community_paid_delivery.py'}


def subject_files(statement):
    """Select one exact known signed inventory, never an arbitrary subset."""
    subjects = statement.get('subjects')
    legacy.require(isinstance(subjects, dict), 'Exact curated installation subjects required')
    names = frozenset(subjects)
    legacy.require(names in (LEGACY_FILES, PREVIOUS_FILES, RECEIPT_FILES, FILES), 'Exact curated installation subjects required')
    return names


def safe(root, name):
    path = PurePosixPath(name)
    legacy.require(name in FILES and not path.is_absolute() and '..' not in path.parts and str(path) == name, 'Unapproved installation subject')
    target = root / name
    legacy.require(target.is_file() and not target.is_symlink() and root.resolve() in target.resolve().parents, 'Missing or unsafe installation subject')
    return target


def inspect(root, source):
    legacy.require(bool(legacy.SHA.fullmatch(source)), 'Exact expected source SHA required')
    path = root / MANIFEST
    legacy.require(path.is_file() and not path.is_symlink() and path.stat().st_size < 1048576, 'Bounded package manifest required')
    statement = json.loads(path.read_text())
    legacy.require(statement.get('schema') == SCHEMA and statement.get('repository') == legacy.REPOSITORY and statement.get('source_sha') == source, 'Wrong package identity/source')
    legacy.require(statement.get('platform') == 'linux/amd64' and statement.get('release_checks_passed') is True and bool(legacy.DIGEST.fullmatch(statement.get('parent_manifest_sha256', ''))), 'Verified native parent candidate required')
    subject_files(statement)
    for name, receipt in statement['subjects'].items():
        item = safe(root, name)
        legacy.require(receipt == {'sha256': legacy.digest(item), 'bytes': item.stat().st_size}, 'Package subject changed')
    metadata = json.loads(safe(root, 'community-installation.json').read_text())
    legacy.require(metadata.get('schema') == 'aiblue.community.install.v1' and metadata.get('source_sha') == source and metadata.get('platform') == 'linux/amd64', 'Wrong runtime installation metadata')
    legacy.require(metadata.get('images') == statement.get('images') and set(metadata.get('images', {})) == SERVICES, 'Runtime image inventory differs')
    legacy.require(metadata.get('image_archive_sha256') == statement['subjects']['pilot-images.tar.gz']['sha256'], 'Image archive differs')
    return statement



def loaded_manifest_ids(root, images):
    """Bind Docker's OCI image IDs to the pinned configs in the verified archive."""
    tags = {image['tag']: image['id'] for image in images.values()}
    manifest_ids = {}
    with tarfile.open(root / 'pilot-images.tar.gz', 'r:gz') as archive:
        try:
            index = archive.getmember('index.json')
        except KeyError:
            return manifest_ids  # Legacy Docker saves expose the config ID only.
        legacy.require(index.isfile() and index.size <= 1048576, 'Unsafe OCI index')
        for descriptor in json.load(archive.extractfile(index))['manifests']:
            name = descriptor.get('annotations', {}).get('io.containerd.image.name', '')
            tag = name.removeprefix('docker.io/library/')
            if tag not in tags:
                continue
            digest = descriptor['digest']
            legacy.require(tag not in manifest_ids and digest.startswith('sha256:') and
                           bool(legacy.DIGEST.fullmatch(digest[7:])), 'Invalid or duplicate OCI image descriptor')
            member = archive.getmember('blobs/sha256/' + digest[7:])
            legacy.require(member.isfile() and member.size == descriptor['size'] and
                           member.size <= 1048576, 'Unsafe OCI image manifest')
            raw = archive.extractfile(member).read()
            legacy.require('sha256:' + hashlib.sha256(raw).hexdigest() == digest and
                           json.loads(raw)['config']['digest'] == tags[tag],
                           'OCI image manifest does not match its pinned configuration')
            manifest_ids[tag] = digest
    return manifest_ids


def prepare(parent, root, source):
    # Existing full candidate gates are reused, not redefined or waived here.
    import pilot_provenance
    verified_parent = pilot_provenance.inspect(parent, source)
    legacy.require(set(verified_parent['images']) == SERVICES, 'Six-image native candidate required')
    legacy.require(not (root / MANIFEST).exists(), 'Package attestation already exists')
    # Curated scripts/descriptors/docs must come byte-for-byte from the parent's
    # exact source snapshot. Parent logs, fixtures and full source stay outside distribution.
    with tarfile.open(parent / 'source.tar.gz', 'r:gz') as archive:
        for name in FILES - {'pilot-images.tar.gz', 'community-installation.json'}:
            item = archive.getmember(name)
            legacy.require(item.isfile() and item.size < 5242880, 'Bounded source subject required')
            raw = archive.extractfile(item).read()
            legacy.require(hashlib.sha256(raw).hexdigest() == legacy.digest(safe(root, name)), 'Installer subject differs from exact source snapshot')
        item = archive.getmember('lang/catalogs/packs.json')
        legacy.require(item.isfile() and item.size < 1048576, 'Bounded language metadata required')
        locales = sorted(code for code, value in json.load(archive.extractfile(item)).items() if value['enabled'])
    metadata = json.loads(safe(root, 'community-installation.json').read_text())
    expected_metadata = {'schema': 'aiblue.community.install.v1', 'source_sha': source, 'platform': 'linux/amd64', 'images': verified_parent['images'], 'image_archive_sha256': verified_parent['subjects']['pilot-images.tar.gz']['sha256'], 'enabled_locales': locales, 'signed': False}
    legacy.require(metadata == expected_metadata, 'Installation metadata is not derived from the exact source and parent images')
    subjects = {name: {'sha256': legacy.digest(safe(root, name)), 'bytes': safe(root, name).stat().st_size} for name in sorted(FILES)}
    legacy.require(subjects['pilot-images.tar.gz']['sha256'] == verified_parent['subjects']['pilot-images.tar.gz']['sha256'], 'Package is not the validated parent image archive')
    statement = {'schema': SCHEMA, 'repository': legacy.REPOSITORY, 'source_sha': source, 'platform': 'linux/amd64', 'release_checks_passed': True, 'parent_manifest_sha256': legacy.digest(parent / pilot_provenance.MANIFEST), 'subjects': subjects, 'images': verified_parent['images'], 'limitations': ['Owner-controlled evidence; not hosted SLSA certification', 'Signature is pending until independently verified; no license rights are conferred']}
    legacy.write_json(root / MANIFEST, statement)
    inspect(root, source)
    return statement


def verify(root, record, source, fingerprint):
    statement = inspect(root, source)
    legacy.require((root / MANIFEST).read_bytes() == (record / MANIFEST).read_bytes(), 'Detached record differs from package manifest')
    public = legacy.normalized_public_key((record / 'signer.pub').read_text())
    legacy.require(public.startswith('ssh-ed25519 ') and legacy.fingerprint(public) == fingerprint, 'Approved signer fingerprint differs')
    with tempfile.TemporaryDirectory(prefix='aiblue-community-verify-') as name:
        allowed = Path(name) / 'allowed-signers'
        allowed.write_text(f'{legacy.PRINCIPAL} namespaces="{legacy.NAMESPACE}" {public}\n')
        legacy.command(['ssh-keygen', '-Y', 'verify', '-f', str(allowed), '-I', legacy.PRINCIPAL, '-n', legacy.NAMESPACE, '-s', str(record / (MANIFEST + '.sig'))], (root / MANIFEST).read_bytes())
    return {'signed': True, 'source_sha': source, 'approved_fingerprint': fingerprint, 'parent_manifest_sha256': statement['parent_manifest_sha256'], 'images': statement['images']}
