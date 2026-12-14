"""Read-only, signed compatibility gate for a supplied Community update.

Not an updater, extension loader, license issuer, or proof of backup restoration.
No configuration, data, package, rights or services are modified.
"""
import argparse
import hashlib
import json
from pathlib import Path
import tempfile
import provenance


def bounded(path):
    if path.is_symlink() or not path.is_file() or path.stat().st_size > 1048576:
        raise ValueError('Bounded regular metadata file required')
    return path.read_bytes()


def unique_fields(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise ValueError('Duplicate signed metadata field')
        result[key] = value
    return result


def verify_record(path, signature, public_key, fingerprint):
    raw = bounded(path)
    public = provenance.normalized_public_key(bounded(public_key).decode())
    if not public.startswith('ssh-ed25519 ') or provenance.fingerprint(public) != fingerprint:
        raise ValueError('Independently approved release signer differs')
    bounded(signature)
    with tempfile.TemporaryDirectory(prefix='aiblue-compatibility-') as tmp:
        allowed = Path(tmp) / 'allowed'
        allowed.write_text(f'{provenance.PRINCIPAL} namespaces="{provenance.NAMESPACE}" {public}\n')
        provenance.command(['ssh-keygen', '-Y', 'verify', '-f', str(allowed), '-I', provenance.PRINCIPAL,
                            '-n', provenance.NAMESPACE, '-s', str(signature)], raw)
    return json.loads(raw, object_pairs_hook=unique_fields), hashlib.sha256(raw).hexdigest()


def check(record, installed, target):
    """Exact revisions and opaque compatibility IDs; never infer license rights."""
    if set(record) != {'schema', 'from_source', 'to_source', 'platform', 'core_packages', 'extensions', 'recovery'}:
        raise ValueError('Exact compatibility fields required')
    if record['schema'] != 'aiblue.community.compatibility.v1':
        raise ValueError('Unsupported compatibility contract')
    for state in (installed, target):
        if not provenance.SHA.fullmatch(state.get('source_sha', '')):
            raise ValueError('Exact source identity required')
    if (record['from_source'], record['to_source'], record['platform']) != (installed['source_sha'], target['source_sha'], target.get('platform')):
        raise ValueError('Unsupported update edge or target platform')
    if record['platform'] != installed.get('platform') or record['platform'] != 'linux/amd64':
        raise ValueError('Installed and target native platform must match')
    if record['recovery'] not in ('verified-schema-compatible', 'coordinated-restore'):
        raise ValueError('Explicit recovery strategy required')
    for group in ('core_packages', 'extensions'):
        if not isinstance(record[group], dict) or not isinstance(installed.get(group), dict):
            raise ValueError('Explicit installed inventory and supported compatibility IDs required')
        for identity, digest in installed[group].items():
            if not isinstance(digest, str) or not provenance.DIGEST.fullmatch(digest):
                raise ValueError('Exact installed component fingerprint required')
            allowed = record[group].get(identity)
            if not isinstance(allowed, list) or digest not in allowed:
                raise ValueError('Installed component compatibility not evidenced')
    return {'compatible': True, 'recovery': record['recovery'], 'rights_created': False,
            'data_changed': False, 'deployment_authorized': False,
            'remaining_operational_gates': ['verified target package', 'drift and resource preflight',
                'exclusive lock and drain', 'fresh backup and isolated restoration',
                'reviewed migrations', 'health and recovery transaction']}


def main():
    p = argparse.ArgumentParser(description=__doc__)
    for name in ('record', 'signature', 'public-key', 'installed', 'target'):
        p.add_argument('--' + name, required=True, type=Path)
    p.add_argument('--fingerprint', required=True)
    a = p.parse_args()
    record, digest = verify_record(a.record, a.signature, a.public_key, a.fingerprint)
    # Inventory files contain metadata only, exported/reviewed by the operator.
    # Live identity/drift must still be checked by the future host transaction.
    result = check(record, json.loads(bounded(a.installed)), json.loads(bounded(a.target)))
    print(json.dumps({**result, 'compatibility_sha256': digest}))


if __name__ == '__main__':
    main()
