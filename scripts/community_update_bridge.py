#!/usr/bin/env python3
"""Prepare an opt-in, read-only Unix-socket mount for the installed application."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import stat
import subprocess
import tempfile

from community_observation import private_bytes
from community_upgrade import write


# Run only after the signed installation has sealed and recorded its migrations.
# The PostgreSQL socket is local to the exact Compose database container.
OBSERVER_ROLE = 'platform_installed_state'
OBSERVER_CREDENTIAL = 'pg-installed-state-password'
OBSERVER_STATE = """
SELECT CASE
    WHEN EXISTS (
        SELECT 1 FROM public.migrations
        WHERE migration = '2026_11_30_000001_provision_installed_state_reader'
    ) THEN COALESCE((
        SELECT CASE
            WHEN rolsuper OR rolcreatedb OR rolcreaterole OR rolinherit
                 OR rolreplication OR rolbypassrls
                 OR EXISTS (SELECT 1 FROM pg_auth_members WHERE member = r.oid OR roleid = r.oid)
                 OR EXISTS (SELECT 1 FROM pg_database WHERE datdba = r.oid)
                 OR EXISTS (SELECT 1 FROM pg_namespace WHERE nspowner = r.oid)
                 OR EXISTS (SELECT 1 FROM pg_class WHERE relowner = r.oid)
                THEN 'invalid'
            WHEN rolcanlogin THEN 'active'
            ELSE 'inactive'
        END FROM pg_roles AS r WHERE rolname = 'platform_installed_state'
    ), 'invalid')
    WHEN EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_installed_state') THEN 'invalid'
    ELSE 'legacy'
END
"""


def provision_installed_state_reader(private, project):
    if not re.fullmatch(r'[a-z0-9][a-z0-9_-]{0,62}', project):
        raise ValueError('Exact Docker Compose project required')
    info = private.lstat()
    if private.resolve() != private or not stat.S_ISDIR(info.st_mode) or info.st_uid != os.geteuid() or info.st_mode & 0o077:
        raise ValueError('Owner-only installed-state configuration required')
    containers = subprocess.run(
        ['docker', 'ps', '--no-trunc', '--filter', 'label=com.docker.compose.project='+project,
         '--filter', 'label=com.docker.compose.service=postgres', '--format', '{{.ID}}'],
        capture_output=True, check=False, timeout=10,
    )
    database = containers.stdout.strip()
    if containers.returncode or not re.fullmatch(rb'[a-f0-9]{64}', database):
        raise RuntimeError('Expected one running PostgreSQL service for the installation')

    parser = ['docker', 'exec', '-i', database.decode(), 'psql', '-X', '-qAt',
              '-v', 'ON_ERROR_STOP=1', '-d', 'aiblue_platform']
    admin = [*parser, '-U', 'platform_migrator', '-h', '/var/run/postgresql']
    def invoke(command, payload=b''):
        return subprocess.run(command, input=payload, capture_output=True, check=False, timeout=30)

    def state():
        result = invoke([*admin, '-w', '-c', OBSERVER_STATE])
        if result.returncode or result.stdout.strip() not in (b'legacy', b'active', b'inactive'):
            raise RuntimeError('Installed-state reader migration or role is inconsistent')
        return result.stdout.strip()

    current = state()
    credential = private / OBSERVER_CREDENTIAL
    exists = credential.exists() or credential.is_symlink()
    if current == b'legacy' and not exists:
        return False
    if current == b'legacy' or (current == b'active' and not exists):
        raise RuntimeError('Installed-state credential cannot be recovered from this installation')
    if not exists:
        # Publish a complete private file before the database can commit LOGIN.
        # Hard-link creation prevents a concurrent resume from replacing it.
        with tempfile.NamedTemporaryFile(dir=private, prefix='.observer-', mode='wb') as pending:
            pending.write(secrets.token_hex(32).encode() + b'\n')
            pending.flush()
            os.fsync(pending.fileno())
            try:
                os.link(pending.name, credential, follow_symlinks=False)
            except FileExistsError:
                pass
            directory = os.open(private, os.O_RDONLY | os.O_DIRECTORY)
            try:
                os.fsync(directory)
            finally:
                os.close(directory)
    secret = private_bytes(credential)
    if not re.fullmatch(rb'[a-f0-9]{64}\n?', secret):
        raise ValueError('Invalid installed-state credential file')
    secret = secret.rstrip(b'\n') + b'\n'

    if current == b'inactive':
        # psql performs SCRAM encryption client-side before issuing ALTER ROLE.
        # No cleartext is placed in a Docker argument, environment or SQL text.
        result = invoke([
            *admin, '-w', '-c', 'BEGIN',
            '-c', "SELECT pg_advisory_xact_lock(1671700825)",
            '-c', "DO $check$ BEGIN IF (SELECT ("+OBSERVER_STATE.strip()+")) <> 'inactive' "
                  "THEN RAISE EXCEPTION 'Observer provisioning state changed'; END IF; END $check$",
            '-c', "SET LOCAL password_encryption = 'scram-sha-256'",
            '-c', '\\password '+OBSERVER_ROLE,
            '-c', 'ALTER ROLE '+OBSERVER_ROLE+' LOGIN', '-c', 'COMMIT',
        ], secret * 2)
        if result.returncode and state() != b'active':
            raise RuntimeError('Installed-state credential activation failed')
    reader = [*parser, '-U', OBSERVER_ROLE, '-h', 'postgres', '-W',
              '-c', 'SELECT current_user']
    authenticated = invoke(reader, secret)
    if authenticated.returncode or authenticated.stdout.strip() != OBSERVER_ROLE.encode():
        raise RuntimeError('Stored installed-state credential did not authenticate')
    rejected = invoke(reader, secrets.token_hex(32).encode() + b'\n')
    if not rejected.returncode:
        raise RuntimeError('Installed-state database login does not require its credential')
    return True





def verified_baseline_inputs(package_root, signature_root, baseline, baseline_signature,
                             public_key, fingerprint, *, edition, expected_source):
    if baseline is None and baseline_signature is None:
        return None
    if any(path is None for path in (package_root, signature_root, baseline, baseline_signature)):
        raise ValueError('Signed installed package and detached platform binding required')
    from community_platform_observation import authenticated_baseline

    package_root, signature_root, baseline, baseline_signature, public_key = tuple(
        Path(path) for path in (package_root, signature_root, baseline, baseline_signature, public_key)
    )
    if not all(path.is_absolute() and path.resolve(strict=True) == path
               for path in (package_root, signature_root, baseline, baseline_signature, public_key)):
        raise ValueError('Canonical clean platform custody required')
    subject = authenticated_baseline(package_root, signature_root, baseline, baseline_signature,
                                     public_key, fingerprint, edition=edition)
    if subject.state['source_sha'] != expected_source:
        raise ValueError('Clean platform binding does not match the sealed source')
    return {
        'schema': 'aiblue.updates.host-inputs.v2',
        'channel_sha256': None,
        'installed': {'root': str(package_root), 'record': str(signature_root)},
        'target': None,
        'baseline': {'record': str(baseline), 'signature': str(baseline_signature), 'public_key': str(public_key)},
        'packages': [],
    }


def prepare(installation, state, public_key, fingerprint, source, app_gid, *, installed_record=None,
            baseline=None, baseline_signature=None, castia_signer=None, crm_signer=None):
    installation = installation.resolve(strict=True)
    private = installation / ".aiblue-install"
    if not (private / "operational.json").is_file() or private.is_symlink():
        raise ValueError("Expected a sealed Community installation")
    baseline_inputs = None
    if baseline is not None or baseline_signature is not None or installed_record is not None:
        from community_observation import record

        bootstrap = record(private / 'bootstrap.json')
        sealed = record(private / 'operational.json')
        configuration = hashlib.sha256(private_bytes(private / 'runtime.env')).hexdigest()
        if (installed_record is None or baseline is None or baseline_signature is None
                or sealed != {'project': bootstrap['project'], 'configuration_sha256': configuration}):
            raise ValueError('Exact sealed Community package and detached platform binding required')
        baseline_inputs = verified_baseline_inputs(
            installation, installed_record, baseline, baseline_signature, public_key,
            fingerprint, edition='community', expected_source=bootstrap['source_sha'])
    return prepare_bridge(installation, private, state, public_key, fingerprint, source, app_gid,
                          baseline_inputs=baseline_inputs, castia_signer=castia_signer, crm_signer=crm_signer)


def prepare_bridge(installation, private, state, public_key, fingerprint, source, app_gid, *,
                   edition="community", installed_package=None, installed_record=None, baseline_inputs=None,
                   castia_signer=None, crm_signer=None):
    if castia_signer is not None and (edition != 'community' or baseline_inputs is None
            or type(castia_signer) is not str or re.fullmatch(r'[a-f0-9]{64}', castia_signer) is None):
        raise ValueError('Explicit pinned CASTIA package signer requires Community baseline custody')
    if crm_signer is not None and (edition != 'community' or baseline_inputs is None
            or type(crm_signer) is not str or re.fullmatch(r'[a-f0-9]{64}', crm_signer) is None):
        raise ValueError('Explicit pinned CRM package signer requires Community baseline custody')
    if not state.is_absolute() or state.resolve() != state or state == installation or installation in state.parents:
        raise ValueError("Use a separate absolute host state directory")
    if not 1 <= app_gid <= 65535:
        raise ValueError("Expected a non-root application group")
    public_key = public_key.resolve(strict=True)
    bridge = state.parent / (state.name + "-socket")
    override = private / "updates-compose.json"
    if any(path.exists() or path.is_symlink() for path in (state, bridge, override)):
        raise ValueError("Existing update bridge configuration must be retained")
    state.mkdir(mode=0o700)
    bridge.mkdir(mode=0o750)
    os.chown(bridge, -1, app_gid)
    bridge.chmod(0o750)
    key = bridge / "bridge.key"
    fd = os.open(key, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o640)
    with os.fdopen(fd, "w") as stream:
        stream.write(secrets.token_hex(32) + "\n")
        os.fchown(stream.fileno(), -1, app_gid)
        os.fchmod(stream.fileno(), 0o640)
        stream.flush()
        os.fsync(stream.fileno())
    config = {
        "installation": str(installation), "state": str(state),
        "key_file": str(key), "socket": str(bridge / "agent.sock"), "socket_gid": app_gid,
        "public_key": str(public_key), "fingerprint": fingerprint, "source": source,
        "edition": edition,
    }
    if edition == "full":
        config.update(installed_package=str(installed_package), installed_record=str(installed_record))
    if baseline_inputs is not None:
        catalog = state / 'independent-inputs.json'
        write(catalog, baseline_inputs)
        config['independent_inputs'] = str(catalog)
        if edition == 'community':
            # The installed detached baseline authenticates this same release signer.
            config['extension_signers'] = {'official.billing': fingerprint}
            if castia_signer is not None:
                config['extension_signers']['official.castia-ct'] = castia_signer
            if crm_signer is not None:
                config['extension_signers']['official.vertical-crm'] = crm_signer
    write(state / "config.json", config)
    write(override, {"services": {"app": {
        "environment": {
            "AIBLUE_UPDATES_SOCKET": "/run/aiblue-updates/agent.sock",
            "AIBLUE_UPDATES_KEY_FILE": "/run/aiblue-updates/bridge.key",
        },
        "volumes": [{
            "type": "bind", "source": str(bridge), "target": "/run/aiblue-updates", "read_only": True,
        }],
    }}})
    return state / "config.json"


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    for key in ("installation", "state", "public-key"):
        parser.add_argument("--" + key, required=True, type=Path)
    parser.add_argument("--fingerprint", required=True)
    parser.add_argument("--source", required=True)
    parser.add_argument('--castia-signer', help='Explicit official CASTIA package signer fingerprint; never inferred from Billing')
    parser.add_argument('--crm-signer', help='Explicit official CRM package signer fingerprint')
    for key in ('installed-record', 'baseline', 'baseline-signature'):
        parser.add_argument('--' + key, type=Path)
    parser.add_argument("--app-gid", type=int, default=82)
    args = parser.parse_args()
    print(prepare(**vars(args)))
