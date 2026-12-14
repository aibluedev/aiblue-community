"""Transfer verified paid Billing delivery into the existing installer catalog."""
import base64
from contextlib import contextmanager, nullcontext
import fcntl
import hashlib
import json
import os
from pathlib import Path
import shutil
import stat
import tempfile

from community_compatibility import unique_fields, verify_record
from community_docker_inventory import composition_record, observation_compose
from community_independent_upgrade import SignedExtension, authenticated_packages
from community_observation import INDEPENDENT_EXTENSION, digest, private_bytes, record
from community_preservation import authenticate_extension_install_admission
from community_update_plan import extension_plan, fields, require
from community_upgrade import write
from community_upgrade_docker import verify_billing_first_delivery

SKU = 'official.billing'
LIMIT = 245760
FILES = {
    'extension-archive': 'billing-package.tar.gz',
    'extension-manifest': 'billing-package.json',
    'extension-signature': 'billing-package.json.sig',
    'platform-baseline': 'platform-baseline.json',
    'platform-signature': 'platform-baseline.json.sig',
    'release-signer': 'signer.pub',
    'install-observation': 'extension-install-observation.json',
    'install-observation-signature': 'extension-install-observation.json.sig',
    'preservation-admission': 'preservation-admission.json',
    'preservation-signature': 'preservation-admission.json.sig',
}


def unpack(raw):
    require(type(raw) is bytes and 0 < len(raw) <= LIMIT, 'Bounded paid delivery required')
    bundle = json.loads(raw, object_pairs_hook=unique_fields)
    fields(bundle, {'installation_approval', 'independent_artifacts'}, 'Exact paid delivery required')
    approval = bundle['installation_approval']
    require(type(approval) is str and 0 < len(approval) <= 8192, 'Bounded paid authorization required')
    artifacts = bundle['independent_artifacts']
    fields(artifacts, set(FILES), 'Exact paid artifact set required')
    contents = {}
    for kind, name in FILES.items():
        entry = artifacts[kind]
        fields(entry, {'filename', 'sha256', 'content'}, 'Exact artifact subject required')
        require(entry['filename'] == name and type(entry['content']) is str, 'Invalid paid artifact')
        payload = base64.b64decode(entry['content'], validate=True)
        require(payload and hashlib.sha256(payload).hexdigest() == entry['sha256'], 'Paid artifact bytes differ')
        contents[kind] = payload
    return approval.encode('utf-8'), contents


def put(path, contents):
    with os.fdopen(os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600), 'wb') as stream:
        stream.write(contents)
        stream.flush()
        os.fsync(stream.fileno())


def signed_claims(raw):
    envelope = json.loads(raw, object_pairs_hook=unique_fields)
    claims = json.loads(base64.b64decode(envelope['payload'], validate=True), object_pairs_hook=unique_fields)
    require(type(claims) is dict and claims.get('purpose') == 'aiblue.billing.independent-paid-first-delivery.v1',
            'Exact paid installation identity required')
    return claims


def authority_identity(claims):
    return {key: value for key, value in claims.items()
            if key not in ('authorization_not_before', 'authorization_expires_at')}


def signed_identity(raw):
    return authority_identity(signed_claims(raw))


def renewal_candidate(inputs, manifest_sha256, approval, call, compose):
    reference = inputs.first_delivery_records[manifest_sha256]
    folder = Path(reference['record']).parent
    if folder.parent != inputs.agent.state or not folder.name.startswith('paid-billing-'):
        return approval  # Manual and other native approvals keep their own authority.
    raw = call(compose + ['exec', '-T', '--user', '82:82', 'app', 'php', 'artisan',
                          'billing:read-staged-delivery', '--renewal', '--no-interaction'])
    if not raw:
        return approval

    refreshed, parts = unpack(raw)
    old, new = signed_claims(approval), signed_claims(refreshed)
    if authority_identity(old) != authority_identity(new):
        return approval
    start, expiry = 'authorization_not_before', 'authorization_expires_at'
    if (any(type(claims.get(field)) is not int for claims in (old, new) for field in (start, expiry))
            or new[start] < old[start] or new[expiry] <= old[expiry]):
        return approval

    # A late lease may change only the signed clock window. Keep the
    # preflight's observation, package, preservation inputs and frozen catalog.
    if (parts['platform-baseline'] != inputs.baseline.record.read_bytes()
            or parts['platform-signature'] != inputs.baseline.signature.read_bytes()
            or any(private_bytes(folder / FILES[kind]) != payload
                   for kind, payload in parts.items()
                   if kind not in ('platform-baseline', 'platform-signature'))):
        return approval
    return refreshed  # The live native verifier remains the authority at use.


@contextmanager
def recovered_profile_lock(private):
    descriptor = os.open(private / 'upgrade.lock', os.O_WRONLY | os.O_NOFOLLOW)
    with os.fdopen(descriptor, 'w') as lock:
        info = os.fstat(lock.fileno())
        require(stat.S_ISREG(info.st_mode) and info.st_uid == os.geteuid(),
                'Protected recovery transaction lock required')
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield


def previous_recovered_profile(public, inputs, retained, previous, approval, plan, parts):
    require(retained is not None and previous is not None, 'Existing paid recovery custody required')
    job = record(public.agent.state / 'job.json')
    operation = public.permits.recovery_operation(include_recovery=True)
    journal = record(public.private / 'upgrade.json')
    recovery = journal.get('recovery') or {}
    require(job.get('state') == 'completed' and job.get('operation') == 'recovery'
            and job.get('operation_kind') == INDEPENDENT_EXTENSION
            and operation['plan'] == plan and journal.get('recovered') is True
            and recovery.get('inflight') is None and not recovery.get('failure')
            and recovery.get('steps') == ['quiesce', 'restore', 'recovery_health', 'verify_recovery', 'reopen_recovery']
            and 'recovered' in journal.get('accepted_observations', {}),
            'Completed inverse of this paid installation required')
    frozen = public.permits.frozen_review(job, plan)
    require(frozen['inputs_sha256'] == inputs.identity,
            'Prior paid installation inputs changed')
    old = inputs.first_delivery_approval(retained['manifest_sha256'])
    require(signed_identity(old) == signed_identity(approval),
            'Paid recovery authorization changed the order or entitlement')
    for kind, name in FILES.items():
        if kind not in ('platform-baseline', 'platform-signature', 'preservation-admission', 'preservation-signature'):
            require(private_bytes(previous / name) == parts[kind],
                    'Paid recovery artifact changed outside the signed preservation pair')
    return previous


def publish_profiles(folder, fixed, previous):
    if previous is not None:
        require(all(private_bytes(path) == payload or path.samefile(previous / path.name)
                    for path, payload in fixed.items()),
                'Existing paid preservation pair differs')
    linked = []
    replaced = []
    try:
        for path, payload in fixed.items():
            if not (path.exists() or path.is_symlink()):
                os.link(folder / path.name, path, follow_symlinks=False)
                linked.append(path)
            elif private_bytes(path) != payload:
                require(previous is not None and path.samefile(previous / path.name),
                        'An independent preservation admission already exists')
                # The old paid custody stays intact. The lock protects the
                # pair; an interruption leaves a rejected mixed signature/record
                # that this same authorized renewal can finish.
                pending = folder / (path.name + '.publish')
                os.link(folder / path.name, pending, follow_symlinks=False)
                os.replace(pending, path)
                replaced.append(path)
    except BaseException:
        for path in reversed(replaced):
            pending = folder / (path.name + '.rollback')
            os.link(previous / path.name, pending, follow_symlinks=False)
            os.replace(pending, path)
        for path in linked:
            path.unlink()
        raise


def stage(public, observed, inputs, call):
    agent = public.agent
    before = observed['inventory']
    # Existing independent and platform operations keep their own custody.
    if (agent.edition != 'community' or inputs.baseline is None or agent.candidate is not None
            or SKU in before['extensions'] or SKU not in inputs.signers):
        return False
    composition = composition_record(public.active_composition_path())
    compose = observation_compose(composition, public.private / 'compose.env')
    raw = call(compose + ['exec', '-T', '--user', '82:82', 'app', 'php', 'artisan',
                         'billing:read-staged-delivery', '--no-interaction'])
    if not raw:
        return False
    approval, parts = unpack(raw)
    require(parts['platform-baseline'] == inputs.baseline.record.read_bytes()
            and parts['platform-signature'] == inputs.baseline.signature.read_bytes(),
            'Paid delivery platform differs from installed custody')
    package_id = hashlib.sha256(parts['extension-manifest']).hexdigest()
    approval_id = hashlib.sha256(approval).hexdigest()
    retained = next((item for item in inputs.data['packages']
                     if item['sku'] == SKU and item['manifest_sha256'] == package_id), None)
    previous = None
    if retained:
        previous = Path(retained['record']).parent
        if previous.parent != agent.state or not previous.name.startswith('paid-billing-'):
            return False  # Never replace a native operator's retained authorization.
        if retained.get('first_delivery_authorization', {}).get('sha256') == approval_id:
            return False

    folder = Path(tempfile.mkdtemp(prefix='paid-billing-', dir=agent.state))
    keep = False
    try:
        for kind, filename in FILES.items():
            if kind not in ('platform-baseline', 'platform-signature'):
                put(folder / filename, parts[kind])
        approval_path = folder / 'first-delivery-approval.json'
        put(approval_path, approval)
        paths = {kind: folder / FILES[kind] for kind in parts}
        package = SignedExtension(paths['extension-manifest'], paths['extension-signature'],
                                  paths['release-signer'], paths['extension-archive'])
        manifests, _ = authenticated_packages({(SKU, package_id): package}, inputs.signers)
        require(manifests[package_id]['payload_sha256'] == hashlib.sha256(parts['extension-archive']).hexdigest(),
                'Paid archive differs from the signed manifest')
        observation, _ = verify_record(paths['install-observation'], paths['install-observation-signature'],
                                       agent.public_key, agent.fingerprint)
        fields(observation, {'schema', 'edition', 'sku', 'manifest_sha256', 'before_inventory_sha256', 'after'},
               'Exact paid installation observation required')
        require(observation['schema'] == 'aiblue.extension-install-observation.v1'
                and observation['edition'] == 'community' and observation['sku'] == SKU
                and observation['manifest_sha256'] == package_id
                and observation['before_inventory_sha256'] == digest(before)
                and observation['after']['extensions'][SKU]['manifest_sha256'] == package_id,
                'Paid observation does not describe this predecessor')
        plan = extension_plan('extension-install', SKU, before, observation['after'], {**inputs.manifests, **manifests})
        verify_billing_first_delivery(call, compose, plan, approval)
        profile = paths['preservation-admission']
        signature = paths['preservation-signature']
        expected_profile, profile_pin = verify_record(profile, signature, agent.public_key, agent.fingerprint)
        require(hashlib.sha256(parts['preservation-admission']).hexdigest() == profile_pin
                and expected_profile['plan_sha256'] == plan['plan_sha256']
                and expected_profile['composition_sha256'] == observed['predecessor_binding']['composition_sha256'],
                'Paid preservation profile does not match the live plan')
        installation, environment = public.permits.identity()
        require(expected_profile['installation_id'] == installation
                and expected_profile['installation_environment_sha256'] == environment,
                'Paid preservation profile does not match this installation')
        # The existing Apply verifier reads these two fixed owner-only files.
        # Never replace a different native operation's signed preservation input.
        fixed = {
            public.private / FILES['preservation-admission']: parts['preservation-admission'],
            public.private / FILES['preservation-signature']: parts['preservation-signature'],
        }
        replacing = previous is not None and any(
            private_bytes(previous / path.name) != payload for path, payload in fixed.items()
        )
        entry = {'sku': SKU, 'manifest_sha256': package_id, 'record': str(package.record),
                 'signature': str(package.signature), 'public_key': str(package.public_key),
                 'archive': str(package.archive),
                 'install_observation': {'record': str(paths['install-observation']),
                                         'signature': str(paths['install-observation-signature']),
                                         'public_key': str(agent.public_key)},
                 'first_delivery_authorization': {'record': str(approval_path), 'sha256': approval_id}}
        packages = [item for item in inputs.data['packages'] if item is not retained] + [entry]
        # Publish only after the detached signatures, observed predecessor and paid approval pass.
        directory = os.open(folder, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try: os.fsync(directory)
        finally: os.close(directory)
        lock = recovered_profile_lock(public.private) if replacing else nullcontext()
        with lock:
            public.permits.validate(observed['capability'])
            require(public.permits.context('check') == observed['context'],
                    'Paid delivery observation expired')
            inputs.check_unchanged()
            prior = (previous_recovered_profile(public, inputs, retained, previous, approval, plan, parts)
                     if replacing else None)
            host_descriptor = folder / 'predecessor-composition.json'
            write(host_descriptor, {**composition, 'inventory': before})
            require(authenticate_extension_install_admission(public.permits, plan, host_descriptor,
                    agent.public_key, agent.fingerprint, profile=profile) == profile_pin,
                    'Existing preservation guard refused the paid installation')
            host_descriptor.unlink()
            publish_profiles(folder, fixed, prior)
            require(all(private_bytes(path) == payload for path, payload in fixed.items()),
                    'Published preservation bytes differ')
            keep = True  # The existing writer can fail after its atomic replacement.
            private = os.open(public.private, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
            try: os.fsync(private)
            finally: os.close(private)
            write(inputs.path, {**inputs.data, 'packages': packages})
        return True
    finally:
        if not keep:
            shutil.rmtree(folder)
