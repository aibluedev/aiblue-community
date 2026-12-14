#!/usr/bin/env python3
"""Private candidate provenance. No keys/services are selected implicitly."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import shutil
import stat
import subprocess
import sys
import tempfile
import zipfile

REPOSITORY = 'aibluedev/aiblue-platform'
PRINCIPAL = 'aiblue-platform-release'
NAMESPACE = 'release-provenance@aiblue-platform'
SUBJECT = 'aiblue-platform-runtime.tar.gz'
MATERIALS = ('composer.lock', 'package-lock.json', 'dependencies.json',
             'installed-checksums.json', 'third-party-notices.txt')
SHA = re.compile(r'[0-9a-f]{40}\Z')
DIGEST = re.compile(r'[0-9a-f]{64}\Z')
FINGERPRINT = re.compile(r'SHA256:[A-Za-z0-9+/]{43}\Z')
ROOT = Path(__file__).resolve().parent.parent


class Failure(Exception):
    pass


def require(condition, message):
    if not condition:
        raise Failure(message)


def digest(path):
    require(path.is_file() and not path.is_symlink(), 'Expected a regular, non-symlink file: '+path.name)
    h = hashlib.sha256()
    with path.open('rb') as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b''):
            h.update(chunk)
    return h.hexdigest()


def write_json(path, value):
    path.write_text(json.dumps(value, sort_keys=True, indent=2)+'\n')


def command(args, data=None):
    result = subprocess.run(args, input=data, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    require(result.returncode == 0, 'Command failed: '+args[0]+' (no signature is accepted)')
    return result.stdout


def prepare(directory, source_sha, head_sha, run_url, event, image_id, platform):
    require(bool(SHA.fullmatch(source_sha)) and bool(SHA.fullmatch(head_sha)), 'Full source/head SHA required')
    require(event in ('push', 'pull_request'), 'Unsupported event')
    require(bool(re.fullmatch(r'https://github.com/'+REPOSITORY+r'/actions/runs/[0-9]+', run_url)), 'Wrong repository/run URL')
    require(bool(re.fullmatch(r'sha256:[0-9a-f]{64}', image_id)), 'Docker image ID required')
    require(platform == 'linux/amd64', 'Candidate platform must be linux/amd64')
    require(not (directory/'provenance.json').exists(), 'Refusing to overwrite provenance')
    artifact = directory/SUBJECT
    statement = {
        'schema': 'aiblue.provenance.v1',
        'repository': REPOSITORY,
        'source_sha': source_sha,
        'head_sha': head_sha,
        'builder': {'workflow': '.github/workflows/ci.yml', 'event': event, 'run_url': run_url},
        'subject': {'name': SUBJECT, 'sha256': digest(artifact), 'bytes': artifact.stat().st_size},
        'image': {'id': image_id, 'platform': platform},
        'materials': {name: digest(directory/'materials'/name) for name in MATERIALS},
    }
    write_json(directory/'provenance.json', statement)
    write_json(directory/'signing-status.json', {'signed': False, 'reason': 'Awaiting owner-authorized signer'})
    return statement


def inspect_candidate(directory, expected_source):
    require(bool(SHA.fullmatch(expected_source)), 'Full expected source SHA required')
    manifest = directory/'provenance.json'
    digest(manifest)
    statement = json.loads(manifest.read_text())
    require(statement.get('schema') == 'aiblue.provenance.v1', 'Unsupported provenance schema')
    require(statement.get('repository') == REPOSITORY, 'Wrong repository')
    require(statement.get('source_sha') == expected_source, 'Source SHA mismatch')
    require(bool(SHA.fullmatch(statement.get('head_sha', ''))), 'Invalid head SHA')
    builder = statement.get('builder', {})
    require(builder.get('workflow') == '.github/workflows/ci.yml', 'Wrong workflow')
    require(builder.get('event') in ('push', 'pull_request'), 'Wrong event')
    require(bool(re.fullmatch(r'https://github.com/'+REPOSITORY+r'/actions/runs/[0-9]+', builder.get('run_url', ''))), 'Invalid run URL')
    require(statement.get('image', {}).get('platform') == 'linux/amd64', 'Wrong platform')
    require(bool(re.fullmatch(r'sha256:[0-9a-f]{64}', statement.get('image', {}).get('id', ''))), 'Invalid image ID')
    subject = statement.get('subject', {})
    require(subject.get('name') == SUBJECT, 'Unexpected artifact name')
    require(subject.get('sha256') == digest(directory/SUBJECT), 'Artifact digest mismatch')
    require(subject.get('bytes') == (directory/SUBJECT).stat().st_size, 'Artifact size mismatch')
    materials = statement.get('materials', {})
    require(set(materials) == set(MATERIALS), 'Unexpected material set')
    for name in MATERIALS:
        require(materials[name] == digest(directory/'materials'/name), 'Material digest mismatch: '+name)
    return statement


def normalized_public_key(text):
    parts = text.strip().split()
    require(len(parts) >= 2 and parts[0] in ('ssh-ed25519', 'sk-ssh-ed25519@openssh.com'), 'An Ed25519 signing key is required')
    require(bool(re.fullmatch(r'[A-Za-z0-9+/=]+', parts[1])), 'Malformed public key')
    return parts[0]+' '+parts[1]+'\n'


def fingerprint(public_key):
    with tempfile.TemporaryDirectory() as temp:
        path = Path(temp)/'signer.pub'
        path.write_text(normalized_public_key(public_key))
        return command(['ssh-keygen', '-l', '-E', 'sha256', '-f', str(path)]).decode().split()[1]


def verify(directory, record, expected_source, trusted_fingerprint):
    require(bool(FINGERPRINT.fullmatch(trusted_fingerprint)), 'An independently approved SHA256 fingerprint is required')
    statement = inspect_candidate(directory, expected_source)
    for name in ('provenance.json', 'provenance.json.sig', 'signer.pub'):
        digest(record/name)
    require(statement['builder']['event'] == 'push' and statement['head_sha'] == expected_source, 'Only a push candidate can be owner-signed')
    require((record/'provenance.json').read_bytes() == (directory/'provenance.json').read_bytes(), 'Signed manifest differs from candidate')
    public = normalized_public_key((record/'signer.pub').read_text())
    require(fingerprint(public) == trusted_fingerprint, 'Signer fingerprint mismatch')
    with tempfile.TemporaryDirectory() as temp:
        allowed = Path(temp)/'allowed-signers'
        allowed.write_text(PRINCIPAL+' namespaces="'+NAMESPACE+'" '+public)
        command(['ssh-keygen', '-Y', 'verify', '-f', str(allowed), '-I', PRINCIPAL,
                 '-n', NAMESPACE, '-s', str(record/'provenance.json.sig')], (record/'provenance.json').read_bytes())
    # This receipt is informational; every verification rechecks the actual signature.
    receipt = {'signed': True, 'scheme': 'openssh-sshsig', 'principal': PRINCIPAL,
               'namespace': NAMESPACE, 'fingerprint': trusted_fingerprint,
               'source_sha': expected_source, 'subject_sha256': statement['subject']['sha256'],
               'manifest_sha256': digest(record/'provenance.json'), 'run_url': statement['builder']['run_url']}
    return receipt


def sign(directory, record, key, expected_source, trusted_fingerprint, authorized):
    require(authorized, 'Owner must explicitly authorize the selected signer; no key is selected automatically')
    require(bool(FINGERPRINT.fullmatch(trusted_fingerprint)), 'Approved key fingerprint required')
    statement = inspect_candidate(directory, expected_source)
    require(statement['builder']['event'] == 'push' and statement['head_sha'] == expected_source, 'Do not sign a PR test-merge candidate')
    if key.suffix == '.pub':
        public = normalized_public_key(key.read_text())
    else:
        # OpenSSH handles any passphrase/hardware prompt locally. Private bytes never enter Python.
        public = normalized_public_key(command(['ssh-keygen', '-y', '-f', str(key)]).decode())
    require(fingerprint(public) == trusted_fingerprint, 'Selected key does not match owner-approved fingerprint')
    record.mkdir(parents=True, exist_ok=False)
    write_json(record/'verification.json', {'signed': False, 'reason': 'Signature not yet verified'})
    shutil.copyfile(directory/'provenance.json', record/'provenance.json')
    (record/'signer.pub').write_text(public)
    command(['ssh-keygen', '-Y', 'sign', '-f', str(key), '-n', NAMESPACE, str(record/'provenance.json')])
    receipt = verify(directory, record, expected_source, trusted_fingerprint)
    write_json(record/'verification.json', receipt)
    return receipt


def extract_candidate(archive, directory):
    allowed = {SUBJECT, 'provenance.json', 'signing-status.json'} | {'materials/'+n for n in MATERIALS}
    with zipfile.ZipFile(archive) as bundle:
        names = [item.filename for item in bundle.infolist() if not item.is_dir()]
        require(len(names) == len(set(names)) and set(names) == allowed, 'Unexpected/duplicate archive paths')
        require(sum(item.file_size for item in bundle.infolist()) < 2 * 1024**3, 'Candidate archive exceeds 2 GiB')
        for item in bundle.infolist():
            require(not stat.S_ISLNK(item.external_attr >> 16), 'Archive symlinks are forbidden')
            if item.is_dir():
                require(item.filename == 'materials/', 'Unexpected directory entry')
                continue
            path = directory/item.filename
            path.parent.mkdir(parents=True, exist_ok=True)
            with bundle.open(item) as src, path.open('xb') as dest:
                shutil.copyfileobj(src, dest)


def fetch_candidate(run_id, source_sha, branch, cache):
    require(bool(SHA.fullmatch(source_sha)), 'Full expected source SHA required')
    require(run_id > 0, 'Valid run ID required')
    run = json.loads(command(['gh', 'api', 'repos/'+REPOSITORY+'/actions/runs/'+str(run_id)]))
    require(run.get('conclusion') == 'success' and run.get('status') == 'completed', 'CI run must have completed successfully')
    require(run.get('event') == 'push' and run.get('head_sha') == source_sha and run.get('head_branch') == branch, 'Run event/source/branch mismatch')
    require(run.get('path') == '.github/workflows/ci.yml', 'Unapproved workflow path')
    require(run.get('head_repository', {}).get('full_name') == REPOSITORY, 'Wrong head repository')
    data = json.loads(command(['gh', 'api', 'repos/'+REPOSITORY+'/actions/runs/'+str(run_id)+'/artifacts?per_page=100']))
    expected_name = 'runtime-candidate-'+source_sha
    artifacts = [a for a in data.get('artifacts', []) if a['name'] == expected_name and not a['expired']]
    require(len(artifacts) == 1, 'Exactly one unexpired runtime candidate is required')
    artifact = artifacts[0]
    transport_digest = artifact.get('digest', '').removeprefix('sha256:')
    require(bool(DIGEST.fullmatch(transport_digest)), 'GitHub transport SHA256 is required')
    cache.mkdir(parents=True, exist_ok=True)
    directory = Path(tempfile.mkdtemp(prefix=str(run_id)+'-', dir=cache))
    archive = directory/'transport.zip'
    with archive.open('xb') as stream:
        result = subprocess.run(['gh', 'api', 'repos/'+REPOSITORY+'/actions/artifacts/'+str(artifact['id'])+'/zip'], stdout=stream)
        require(result.returncode == 0, 'GitHub artifact download failed')
    require(digest(archive) == transport_digest, 'GitHub artifact transport digest mismatch')
    candidate = directory/'candidate'
    candidate.mkdir()
    extract_candidate(archive, candidate)
    statement = inspect_candidate(candidate, source_sha)
    require(statement['head_sha'] == source_sha and statement['builder']['event'] == 'push', 'Candidate event/head mismatch')
    require(statement['builder']['run_url'] == 'https://github.com/'+REPOSITORY+'/actions/runs/'+str(run_id), 'Candidate run URL mismatch')
    return candidate


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest='operation', required=True)
    build = sub.add_parser('prepare')
    build.add_argument('--candidate', type=Path, required=True)
    for arg in ('source-sha', 'head-sha', 'run-url', 'event', 'image-id', 'platform'):
        build.add_argument('--'+arg, required=True)
    inspect = sub.add_parser('inspect')
    inspect.add_argument('--candidate', type=Path, required=True)
    inspect.add_argument('--source-sha', required=True)
    check = sub.add_parser('verify')
    check.add_argument('--candidate', type=Path, required=True)
    check.add_argument('--record', type=Path, required=True)
    check.add_argument('--source-sha', required=True)
    check.add_argument('--fingerprint', required=True)
    owner = sub.add_parser('sign-run')
    owner.add_argument('--run', type=int, required=True)
    owner.add_argument('--source-sha', required=True)
    owner.add_argument('--branch', required=True)
    owner.add_argument('--key', type=Path, required=True)
    owner.add_argument('--fingerprint', required=True)
    owner.add_argument('--authorize-signer', action='store_true')
    args = parser.parse_args()
    if args.operation == 'prepare':
        output = prepare(args.candidate, args.source_sha, args.head_sha, args.run_url, args.event, args.image_id, args.platform)
    elif args.operation == 'inspect':
        output = inspect_candidate(args.candidate, args.source_sha)
    elif args.operation == 'verify':
        output = verify(args.candidate, args.record, args.source_sha, args.fingerprint)
    else:
        require(args.authorize_signer, 'Only the owner may authorize a signer; --authorize-signer is required')
        require(bool(FINGERPRINT.fullmatch(args.fingerprint)), 'Approved fingerprint required before downloading/signing')
        candidate = fetch_candidate(args.run, args.source_sha, args.branch, ROOT/'.artifacts'/'provenance')
        statement = inspect_candidate(candidate, args.source_sha)
        record = ROOT/'docs'/'provenance'/'signatures'/args.source_sha/statement['subject']['sha256']
        output = sign(candidate, record, args.key.resolve(), args.source_sha, args.fingerprint, args.authorize_signer)
        output.update(candidate_directory=str(candidate), record_directory=str(record))
    print(json.dumps(output, sort_keys=True, indent=2))


if __name__ == '__main__':
    try:
        main()
    except (Failure, OSError, ValueError, KeyError, zipfile.BadZipFile) as error:
        print('Provenance verification failed: '+str(error), file=sys.stderr)
        sys.exit(1)
