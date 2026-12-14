"""Owner-controlled private pilot channel. Does not assert GitHub CI, publish, load images or deploy."""
import argparse
from collections import Counter
import hashlib
import json
from pathlib import Path, PurePosixPath
import shutil
import tarfile
import tempfile
import provenance as legacy

REQUIRED = {'repository', 'contracts', 'provenance', 'backup_restore', 'runtime_smoke', 'compose', 'reproducibility'}
IMAGES = {'runtime', 'web', 'parser', 'audio'}  # Legacy v1 remains verifiable.
WORD_IMAGES = IMAGES | {'word-parser'}
WEBSITE_IMAGES = WORD_IMAGES | {'website-fetcher'}
MANIFEST = 'pilot-provenance.json'


def validate_check_names(names):
    counts = Counter(iter(names))
    missing = REQUIRED - counts.keys()
    unexpected = counts.keys() - REQUIRED
    duplicate = {name for name, count in counts.items() if count > 1}
    legacy.require(not (missing or unexpected or duplicate),
                   f'Missing source-bound checks (missing={sorted(missing)}, '
                   f'unexpected={sorted(unexpected)}, duplicate={sorted(duplicate)})')


def unique_json_object(pairs):
    result = dict(pairs)
    legacy.require(len(result) == len(pairs), 'Duplicate property in provenance JSON')
    return result


def safe(root, name):
    p = PurePosixPath(name)
    legacy.require(not p.is_absolute() and '..' not in p.parts and str(p) == name, 'Unsafe candidate path')
    path = root / name
    legacy.require(path.is_file() and not path.is_symlink() and root.resolve() in path.resolve().parents, 'Missing/unsafe subject')
    return path


def inspect_images(path, source, expected_images=None, required_labels=None):
    with tarfile.open(path, 'r:gz') as archive:
        members = archive.getmembers()
        legacy.require(len(members) < 100000, 'Too many archive members')
        for member in members:
            p = PurePosixPath(member.name)
            legacy.require(not p.is_absolute() and '..' not in p.parts and not member.issym() and not member.islnk(), 'Unsafe image archive path')
        item = archive.getmember('manifest.json')
        legacy.require(item.size < 65536, 'Oversized image manifest')
        manifest = json.load(archive.extractfile(item))
        expected_images = expected_images or {4: IMAGES, 5: WORD_IMAGES, 6: WEBSITE_IMAGES}.get(len(manifest))
        legacy.require(expected_images is not None, 'Unsupported image inventory size')
        legacy.require(len(manifest) == len(expected_images), 'Exact private application image inventory required')
        found = {}
        for image in manifest:
            cfg = archive.getmember(image['Config'])
            legacy.require(cfg.isfile() and cfg.size < 1048576, 'Unsafe image configuration')
            raw = archive.extractfile(cfg).read()
            config = json.loads(raw)
            legacy.require(config.get('architecture') == 'amd64' and config.get('os') == 'linux', 'Image must be linux/amd64')
            legacy.require(config.get('config', {}).get('Labels', {}).get('org.opencontainers.image.revision') == source, 'Image source label mismatch')
            tags = image.get('RepoTags', [])
            service = next((x for x in expected_images if f'aiblue-platform-pilot-{x}:{source}' in tags), None)
            legacy.require(service is not None and service not in found, 'Unexpected or duplicate application image')
            labels = config.get('config', {}).get('Labels', {})
            legacy.require(all(labels.get(key) == value for key, value in (required_labels or {}).get(service, {}).items()),
                           'Required image edition or module label mismatch')
            found[service] = {'id': 'sha256:' + hashlib.sha256(raw).hexdigest(), 'platform': 'linux/amd64', 'tag': f'aiblue-platform-pilot-{service}:{source}'}
        legacy.require(set(found) == expected_images, 'Missing application image')
        return found


def inspect(directory, source):
    legacy.require(bool(legacy.SHA.fullmatch(source)), 'Full expected source SHA required')
    statement = json.loads(safe(directory, MANIFEST).read_text())
    legacy.require(statement.get('schema') in ('aiblue.pilot-provenance.v1', 'aiblue.pilot-provenance.v2', 'aiblue.pilot-provenance.v3') and statement.get('source_sha') == source and statement.get('repository') == legacy.REPOSITORY, 'Wrong pilot provenance identity/source')
    legacy.require(statement.get('builder') == 'owner-controlled-private-pilot', 'Not the explicit local pilot channel')
    subjects = statement.get('subjects', {})
    legacy.require({'pilot-images.tar.gz', 'source.tar.gz', 'checks.json'} <= set(subjects), 'Required subjects missing')
    for name, expected in subjects.items():
        path = safe(directory, name)
        legacy.require(expected == {'sha256': legacy.digest(path), 'bytes': path.stat().st_size}, 'Subject bytes/digest mismatch')
    checks = json.loads(safe(directory, 'checks.json').read_text(), object_pairs_hook=unique_json_object)
    legacy.require(checks.get('source_sha') == source, 'Wrong checks source SHA')
    validate_check_names(checks.get('checks', {}))
    for check in checks['checks'].values():
        legacy.require(check.get('exit') == 0 and check.get('log') in subjects and check.get('log_sha256') == legacy.digest(safe(directory, check['log'])), 'Check did not pass or its log changed')
    expected = {'aiblue.pilot-provenance.v1': IMAGES, 'aiblue.pilot-provenance.v2': WORD_IMAGES, 'aiblue.pilot-provenance.v3': WEBSITE_IMAGES}[statement['schema']]
    images = inspect_images(safe(directory, 'pilot-images.tar.gz'), source, expected)
    legacy.require(statement.get('images') == images, 'Image inventory mismatch')
    return statement


def prepare(directory, source, files):
    legacy.require(not (directory / MANIFEST).exists(), 'Refusing to overwrite a manifest')
    legacy.require(bool(legacy.SHA.fullmatch(source)), 'Full source SHA required')
    subjects = {name: {'sha256': legacy.digest(safe(directory, name)), 'bytes': safe(directory, name).stat().st_size} for name in files}
    images = inspect_images(directory / 'pilot-images.tar.gz', source)
    schema = {frozenset(IMAGES): 'aiblue.pilot-provenance.v1', frozenset(WORD_IMAGES): 'aiblue.pilot-provenance.v2', frozenset(WEBSITE_IMAGES): 'aiblue.pilot-provenance.v3'}.get(frozenset(images))
    legacy.require(schema is not None, 'Unsupported image inventory')
    statement = {'schema': schema, 'repository': legacy.REPOSITORY, 'source_sha': source, 'builder': 'owner-controlled-private-pilot', 'subjects': subjects, 'images': images, 'limitations': ['Owner-controlled execution evidence, not independent SLSA certification', 'Same-source clean rebuild is measured in this build window; future OS repository availability is not guaranteed']}
    legacy.write_json(directory / MANIFEST, statement)
    inspect(directory, source)
    return statement


def verify(directory, record, source, fingerprint):
    statement = inspect(directory, source)
    legacy.require((record / MANIFEST).read_bytes() == (directory / MANIFEST).read_bytes(), 'Signed manifest differs')
    public = legacy.normalized_public_key((record / 'signer.pub').read_text())
    legacy.require(public.startswith('ssh-ed25519 ') and legacy.fingerprint(public) == fingerprint, 'Signer fingerprint mismatch')
    with tempfile.TemporaryDirectory(prefix='aiblue-pilot-verify-') as tmp:
        allowed = Path(tmp) / 'allowed-signers'
        allowed.write_text(f'{legacy.PRINCIPAL} namespaces="{legacy.NAMESPACE}" {public}\n')
        legacy.command(['ssh-keygen', '-Y', 'verify', '-f', str(allowed), '-I', legacy.PRINCIPAL, '-n', legacy.NAMESPACE, '-s', str(record / (MANIFEST + '.sig'))], (directory / MANIFEST).read_bytes())
    return {'signed': True, 'source_sha': source, 'manifest_sha256': legacy.digest(directory / MANIFEST), 'approved_fingerprint': fingerprint, 'images': statement['images']}


def sign(directory, record, source, key, fingerprint, authorized):
    legacy.require(authorized, 'Explicit owner fingerprint authorization required')
    inspect(directory, source)
    public = legacy.normalized_public_key(legacy.command(['ssh-keygen', '-y', '-f', str(key)]).decode())
    legacy.require(public.startswith('ssh-ed25519 ') and legacy.fingerprint(public) == fingerprint, 'Selected signer does not match approved fingerprint')
    record.mkdir(parents=True, exist_ok=False)
    legacy.write_json(record / 'verification.json', {'signed': False})
    shutil.copyfile(directory / MANIFEST, record / MANIFEST)
    (record / 'signer.pub').write_text(public)
    legacy.command(['ssh-keygen', '-Y', 'sign', '-f', str(key), '-n', legacy.NAMESPACE, str(record / MANIFEST)])
    receipt = verify(directory, record, source, fingerprint)
    legacy.write_json(record / 'verification.json', receipt)
    return receipt


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['prepare', 'inspect', 'sign', 'verify'])
    parser.add_argument('--candidate', type=Path, required=True)
    parser.add_argument('--source-sha', required=True)
    parser.add_argument('--file', action='append', default=[])
    parser.add_argument('--record', type=Path)
    parser.add_argument('--key', type=Path)
    parser.add_argument('--fingerprint')
    parser.add_argument('--authorize-signer', action='store_true')
    args = parser.parse_args()
    if args.action == 'prepare':
        result = prepare(args.candidate, args.source_sha, args.file)
    elif args.action == 'inspect':
        result = inspect(args.candidate, args.source_sha)
    elif args.action == 'verify':
        result = verify(args.candidate, args.record, args.source_sha, args.fingerprint)
    else:
        result = sign(args.candidate, args.record, args.source_sha, args.key, args.fingerprint, args.authorize_signer)
    print(json.dumps(result, indent=2))


if __name__ == '__main__':
    main()
