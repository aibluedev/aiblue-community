"""One-shot installed-state observation permits owned by the existing host agent.

Only trusted host code issues permits. PHP redeems them over the existing Unix
socket; the app-readable bridge HMAC does not mint or authorize a permit.
No tenant list, user session, signing key or completion assertion is accepted.
"""
from contextlib import contextmanager
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import stat
import time

from community_compatibility import unique_fields
from community_upgrade import write
from community_update_plan import uuid

PURPOSE = 'community-installed-state'
REQUEST = 'aiblue.community.installed-state-request.v1'
AUTHORIZATION = 'aiblue.community.installed-state-authorization.v1'
HEX = re.compile(r'[a-f0-9]{64}\Z')
OPERATION = re.compile(r'[a-f0-9]{32}\Z')
EXTENSION_OPERATIONS = frozenset({'extension-install', 'extension-update', 'extension-bulk-update'})
INDEPENDENT_EXTENSION = 'independent-extension'
INDEPENDENT_PLATFORM = 'independent-platform'


def require(value):
    if not value:
        raise ValueError('Installed-state observation authorization unavailable')


def digest(value):
    return hashlib.sha256(json.dumps(value, sort_keys=True, separators=(',', ':')).encode()).hexdigest()


def private_bytes(path):
    with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb') as stream:
        info = os.fstat(stream.fileno())
        require(stat.S_ISREG(info.st_mode) and info.st_uid == os.geteuid()
                and not info.st_mode & 0o077 and 0 < info.st_size <= 1048576)
        raw = stream.read(1048577)
        require(len(raw) == info.st_size)
    return raw


def record(path):
    value = json.loads(private_bytes(path), object_pairs_hook=unique_fields)
    require(type(value) is dict)
    return value


def new_execution_workspace(state, operation_id):
    """Reserve fresh custody without rewriting an active release or its inverse."""
    require(isinstance(operation_id, str) and OPERATION.fullmatch(operation_id))
    state = Path(state)
    info = state.lstat()
    require(state.is_absolute() and state.resolve() == state and stat.S_ISDIR(info.st_mode)
            and info.st_uid == os.geteuid() and not info.st_mode & 0o077)
    workspace = state / ('independent-work-' + operation_id)
    # No reuse: an earlier forward descriptor can still be live or restorable.
    workspace.mkdir(mode=0o700)
    return workspace


def execution_predecessor(workspace, private):
    """Read the operation's own authenticated predecessor, including on recovery."""
    workspace, private = Path(workspace), Path(private)
    if not re.fullmatch(r'independent-work-[a-f0-9]{32}', workspace.name):
        return private / 'composition.json'
    path = workspace / 'predecessor-composition.json'
    binding = record(workspace / 'predecessor-binding.json')
    require(set(binding) == {'composition_sha256', 'compose_environment_sha256'}
            and hashlib.sha256(private_bytes(path)).hexdigest() == binding['composition_sha256']
            and hashlib.sha256(private_bytes(private / 'compose.env')).hexdigest()
                == binding['compose_environment_sha256'])
    return path


class ObservationPermits:
    def __init__(self, installation, state, *, edition='community'):
        self.installation, self.state = Path(installation), Path(state)
        require(edition in ('community', 'full'))
        self.edition = edition
        self.private = self.installation / ('.aiblue-install' if edition == 'community' else 'private')
        # Agent evidence and leases must survive restoration of installation state.
        require(not self.state.is_relative_to(self.installation)
                and not self.installation.is_relative_to(self.state))
        for directory in (self.private, self.state):
            info = directory.lstat()
            require(directory.resolve() == directory and stat.S_ISDIR(info.st_mode)
                    and info.st_uid == os.geteuid() and not info.st_mode & 0o077)

    def identity(self):
        raw = private_bytes(self.private / 'runtime.env')
        assignments = [line for line in raw.splitlines()
                       if re.match(rb'\s*(?:export\s+)?AIBLUE_INSTALLATION_ID\s*(?:=|$)', line)]
        require(len(assignments) == 1 and assignments[0].startswith(b'AIBLUE_INSTALLATION_ID='))
        encoded = assignments[0].split(b'=', 1)[1]
        # The Full installer writes its UUID directly into the Compose env file.
        # Keep hashing the exact retained bytes, and accept no shell expansion.
        if self.edition == 'full' and len(encoded) == 36:
            installation = encoded.decode('ascii')
        else:
            installation = json.loads(encoded)
        require(uuid(installation))
        return installation, hashlib.sha256(raw).hexdigest()

    def bind_check(self, candidate):
        """Called only after the agent verifies its signed candidate for an explicit Check."""
        job = record(self.state / 'job.json')
        intent = job.get('observation_intent', {})
        now = int(time.time())
        require(type(intent) is dict and OPERATION.fullmatch(intent.get('operation_id', ''))
                and type(intent.get('issued_at')) is int and 0 <= now - intent['issued_at'] <= 300)
        require(HEX.fullmatch(candidate.get('id', '')) and HEX.fullmatch(candidate.get('archive_sha256', '')))
        installation, _ = self.identity()
        job['observation_binding'] = {'installation_id': installation,
            'operation_id': intent['operation_id'], 'candidate_subject_sha256': candidate['archive_sha256'],
            'candidate_record_sha256': candidate['id'], 'plan_sha256': None,
            'intent_expires_at': intent['issued_at'] + 300}
        write(self.state / 'job.json', job)

    def bind_installed_check(self, subject):
        """Explicit Check may inspect its VERIFIED installed artifact with no
        newer channel. This never authorizes a plan, download or execution.
        """
        from community_platform_observation import PlatformSubject
        require(isinstance(subject, PlatformSubject) and HEX.fullmatch(subject.state['package_sha256']))
        job = record(self.state / 'job.json')
        intent = job.get('observation_intent', {})
        require(job.get('state') not in ('applying', 'downloading') and type(intent) is dict
                and OPERATION.fullmatch(intent.get('operation_id', ''))
                and type(intent.get('issued_at')) is int
                and intent['issued_at'] <= int(time.time()) < intent['issued_at'] + 300)
        installation, _ = self.identity()
        job['observation_binding'] = {'installation_id': installation, 'operation_id': intent['operation_id'],
            'candidate_subject_sha256': subject.state['package_sha256'],
            'candidate_record_sha256': subject.state['package_sha256'], 'plan_sha256': None,
            'intent_expires_at': intent['issued_at'] + 300}
        write(self.state / 'job.json', job)

    def frozen_review(self, job, plan):
        release = job['release']
        folder = self.state / 'frozen-plans'
        require(HEX.fullmatch(release) and folder.resolve() == folder)
        preview = record(folder / (release + '.json'))
        uses = record(self.state / 'frozen-plan-uses.json')
        actor = job.get('actor')
        require(type(actor) is int and actor > 0 and preview.get('actor') == actor
                and preview.get('sha256') == release and preview.get('state') == 'frozen'
                and preview.get('plan') == plan
                and digest({k: v for k, v in preview.items() if k not in ('sha256', 'state')}) == release
                and preview.get('installation_id') == plan['before']['installation_id']
                and uses.get(release) == {'actor': actor, 'nonce': job['approval_nonce'],
                                          'plan_sha256': plan['plan_sha256']})

        return preview

    def independent_subject(self, job, plan):
        from community_update_plan import PLATFORM, RECOVERY, inventory, platform

        preview = self.frozen_review(job, plan)
        before, after = plan['before'], plan['after']
        inventory(before)
        inventory(after)
        operation = plan['operation']
        if job.get('operation_kind') == INDEPENDENT_PLATFORM:
            require(operation == 'community-update' and plan['eligibility'] is None
                    and HEX.fullmatch(plan['edge_sha256'] or '') and plan['recovery'] in RECOVERY
                    and before['source_sha'] != after['source_sha']
                    and before['package_sha256'] != after['package_sha256']
                    and all(before[key] == after[key] for key in before.keys() - PLATFORM)
                    and preview.get('selection') == [after['package_sha256']])
            return after['package_sha256']
        require(job.get('operation_kind') == INDEPENDENT_EXTENSION and operation in EXTENSION_OPERATIONS)
        require(platform(before) == platform(after) and before['core_packages'] == after['core_packages']
                and plan['edge_sha256'] is None and plan['recovery'] == 'coordinated-restore')
        before_extensions, after_extensions = before['extensions'], after['extensions']
        selected = [sku for sku in sorted(after_extensions) if after_extensions[sku] != before_extensions.get(sku)]
        require(set(before_extensions) <= set(after_extensions)
                and ((operation == 'extension-bulk-update' and 2 <= len(selected) <= 32)
                     or (operation in ('extension-install', 'extension-update') and len(selected) == 1)))
        if operation == 'extension-install':
            require(selected[0] not in before_extensions and after_extensions[selected[0]]['active'] is False)
        else:
            require(set(selected) <= set(before_extensions))
        packages = [{key: after_extensions[sku][key] for key in ('manifest_sha256', 'payload_sha256')}
                    for sku in selected]
        require(preview.get('selection') == sorted(item['manifest_sha256'] for item in packages))
        if len(packages) == 1:
            return packages[0]['payload_sha256']
        return digest({'schema': 'aiblue.extension-selection-subject.v1', 'packages': packages})

    def bind_plan(self, plan, approval_nonce, *, workspace=None):
        """Bind the verified derived plan to the agent's already approved Apply job."""
        job = record(self.state / 'job.json')
        installation, environment = self.identity()
        require(job.get('state') == 'applying' and job.get('approval_nonce') == approval_nonce
                and OPERATION.fullmatch(job.get('operation_id', '')) and HEX.fullmatch(job.get('release', '')))
        require(plan['before']['installation_id'] == installation == plan['after']['installation_id']
                and HEX.fullmatch(plan.get('plan_sha256', ''))
                and digest({key: value for key, value in plan.items() if key != 'plan_sha256'}) == plan['plan_sha256'])
        kind = job.get('operation_kind')
        if kind in (INDEPENDENT_PLATFORM, INDEPENDENT_EXTENSION):
            require(workspace is not None and Path(workspace).is_relative_to(self.state))
            subject = self.independent_subject(job, plan)
        else:
            require(kind is None and plan['operation'] == 'community-update')
            candidate = record(self.state / job['release'] / 'approved-release.json')
            require(candidate.get('id') == job['release'] and HEX.fullmatch(candidate.get('archive_sha256', ''))
                    and candidate.get('from_source') == plan['before']['source_sha']
                    and candidate.get('to_source') == plan['after']['source_sha'])
            subject = candidate['archive_sha256']
        job['observation_binding'] = {'installation_id': installation, 'operation_id': job['operation_id'],
            'candidate_subject_sha256': subject, 'candidate_record_sha256': job['release'],
            'plan_sha256': plan['plan_sha256'], 'intent_expires_at': None}
        if workspace is not None:
            path = Path(workspace)
            info = path.lstat()
            require(path.resolve() == path and stat.S_ISDIR(info.st_mode)
                    and info.st_uid == os.geteuid() and not info.st_mode & 0o077
                    and path != self.private and self.private not in path.parents)
            operations = self.state / 'operations'
            operations.mkdir(mode=0o700, exist_ok=True)
            info = operations.lstat()
            require(operations.resolve() == operations and stat.S_ISDIR(info.st_mode)
                    and info.st_uid == os.geteuid() and not info.st_mode & 0o077)
            operation = {'schema': 'aiblue.community.operation-context.v1', 'plan': plan,
                         'binding': job['observation_binding'], 'forward_approval_nonce': approval_nonce,
                         'installation_environment_sha256': environment, 'workspace': str(path)}
            if kind == INDEPENDENT_PLATFORM:
                operation['operation_kind'] = kind
            saved = operations / (job['operation_id'] + '.json')
            require(not saved.exists() or record(saved) == operation)
            if not saved.exists():
                write(saved, operation)
        write(self.state / 'job.json', job)

    def verify_saved_subject(self, job, operation):
        plan, binding = operation['plan'], operation['binding']
        kind = operation.get('operation_kind')
        require(kind in (None, INDEPENDENT_PLATFORM))
        if plan['operation'] in EXTENSION_OPERATIONS:
            require(kind is None)
            kind = INDEPENDENT_EXTENSION
        require(kind == job.get('operation_kind'))
        if kind is not None:
            require(binding['candidate_subject_sha256'] == self.independent_subject(job, plan))

    def recovery_operation(self, *, include_recovery=False):
        """Read the current frozen host operation, including after channel refresh."""
        job = record(self.state / 'job.json')
        operation_id = job.get('operation_id', '')
        require(isinstance(operation_id, str) and OPERATION.fullmatch(operation_id))
        operation = record(self.state / 'operations' / (operation_id + '.json'))
        fields = {'schema', 'plan', 'binding', 'forward_approval_nonce', 'installation_environment_sha256', 'workspace'}
        require(set(operation) in (fields, fields | {'operation_kind'})
                and operation['schema'] == 'aiblue.community.operation-context.v1')
        plan, binding = operation['plan'], operation['binding']
        installation, environment = self.identity()
        require(type(plan) is dict and type(binding) is dict
                and digest({k: v for k, v in plan.items() if k != 'plan_sha256'}) == plan.get('plan_sha256')
                and binding.get('plan_sha256') == plan['plan_sha256']
                and binding.get('operation_id') == operation_id
                and binding.get('installation_id') == installation == plan['before']['installation_id']
                and installation == plan['after']['installation_id']
                and operation['installation_environment_sha256'] == environment
                and binding.get('candidate_record_sha256') == job.get('release'))
        self.verify_saved_subject(job, operation)
        journal = record(self.private / 'upgrade.json')
        require(journal.get('identity', {}).get('plan_sha256') == plan['plan_sha256']
                and journal.get('identity', {}).get('approval_nonce') == operation['forward_approval_nonce']
                and 'backup' in journal.get('steps', [])
                and (include_recovery or (not journal.get('recovered') and not journal.get('recovery'))))
        return operation

    def enroll_recovery(self, actor, release, operation_id, nonce, *, ttl=120):
        """Record an operator-confirmed intent; never invoke an updater or shell."""
        require(type(actor) is int and actor > 0 and isinstance(nonce, str) and OPERATION.fullmatch(nonce)
                and isinstance(operation_id, str) and OPERATION.fullmatch(operation_id)
                and type(ttl) is int and 1 <= ttl <= 300)
        with self.locked():
            # Nonblocking avoids inversion with the canonical transaction, which
            # holds upgrade.lock before consulting this same observation ledger.
            lock_path = self.private / 'upgrade.lock'
            with os.fdopen(os.open(lock_path, os.O_WRONLY | os.O_CREAT | os.O_NOFOLLOW, 0o600), 'w') as lock:
                info = os.fstat(lock.fileno())
                require(stat.S_ISREG(info.st_mode) and info.st_uid == os.geteuid()
                        and not info.st_mode & 0o077)
                fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                operation = self.recovery_operation()
                journal = record(self.private / 'upgrade.json')
                if journal.get('completed') or 'reopen' in journal.get('steps', []) or journal.get('inflight') == 'reopen':
                    raise ValueError('Post-release snapshot restore requires separate data reconciliation')
                job = record(self.state / 'job.json')
                require(job.get('state') in ('interrupted', 'completed')
                        and (job['state'] != 'interrupted' or job.get('operation') == 'applying')
                        and release == operation['binding']['candidate_record_sha256']
                        and operation_id == operation['binding']['operation_id']
                        and nonce != operation['forward_approval_nonce'])
                now = int(time.time())
                previous = job.get('recovery_approval')
                require(previous is None or (type(previous) is dict and type(previous.get('expires_at')) is int
                                            and previous['expires_at'] <= now and previous.get('nonce') != nonce))
                authorization = job.get('recovery_authorization', {})
                require(type(authorization) is dict and authorization.get('nonce') != nonce)
                # Restore the frozen binding, not a caller-supplied plan/scope or
                # a newer channel check's pre-plan observation binding.
                job['observation_binding'] = operation['binding']
                job['recovery_approval'] = {'nonce': nonce, 'actor': actor, 'issued_at': now, 'expires_at': now + ttl,
                    'plan_sha256': operation['plan']['plan_sha256'], 'operation_id': operation['binding']['operation_id'],
                    'installation_id': operation['binding']['installation_id']}
                write(self.state / 'job.json', job)
                return {'state': 'authorized', 'expires_at': now + ttl, 'execution': 'not_started'}

    def recovery_status(self):
        """Return only public operator metadata, never paths, keys or full plans."""
        try:
            operation = self.recovery_operation(include_recovery=True)
            job = record(self.state / 'job.json')
            journal = record(self.private / 'upgrade.json')
            state = journal.get('recovery')
            if type(state) is dict:
                allowed = ('quiesce', 'restore', 'recovery_health', 'verify_recovery', 'reopen_recovery')
                phase = state.get('inflight')
                require(phase is None or phase in allowed)
                failure = state.get('failure')
                if failure is not None:
                    require(type(failure) is dict and failure.get('code') == 'recovery_verification_failed'
                            and failure.get('phase') == phase and failure.get('closure') in ('maintenance', 'unverified'))
                return {'release': operation['binding']['candidate_record_sha256'],
                        'operation': operation['binding']['operation_id'], 'plan': operation['plan']['plan_sha256'],
                        'state': 'recovered' if journal.get('recovered') else ('reconciliation_required' if failure else 'recovering'),
                        'expires_at': None, 'execution': phase or 'finished',
                        'failure_code': failure['code'] if failure else None,
                        'maintenance': failure['closure'] if failure else 'unverified'}
            if job.get('state') not in ('interrupted', 'completed'):
                return None
            if journal.get('completed') or 'reopen' in journal.get('steps', []) or journal.get('inflight') == 'reopen':
                return {'release': operation['binding']['candidate_record_sha256'],
                        'operation': operation['binding']['operation_id'], 'plan': operation['plan']['plan_sha256'],
                        'state': 'reconciliation_required', 'expires_at': None, 'execution': 'post_release_data_epoch'}
            intent = job.get('recovery_approval')
            authorized = type(intent) is dict and type(intent.get('expires_at')) is int and intent['expires_at'] > int(time.time())
            return {'release': operation['binding']['candidate_record_sha256'],
                    'operation': operation['binding']['operation_id'],
                    'plan': operation['plan']['plan_sha256'],
                    'state': 'authorized' if authorized else 'available',
                    'expires_at': intent['expires_at'] if authorized else None,
                    'execution': 'not_started'}
        except (OSError, ValueError, KeyError, TypeError):
            return None

    def authorize_recovery(self, plan, nonce):
        """Consume a fresh recovery intent enrolled by the SAME trusted agent.

        Enrollment uses the existing operator/MFA/password-confirmed Update
        Center action and the same trusted agent. Installed-state capability
        requests cannot enroll an intent. A caller nonce, bridge HMAC or old
        forward approval alone is not recovery authority. This consumer never
        creates an approval.
        """
        with self.locked():
            job = record(self.state / 'job.json')
            approval = job.get('recovery_approval')
            binding = job.get('observation_binding')
            now = int(time.time())
            installation, _ = self.identity()
            require(type(approval) is dict and set(approval) == {
                'nonce', 'actor', 'issued_at', 'expires_at', 'plan_sha256', 'operation_id', 'installation_id'}
                and isinstance(nonce, str) and OPERATION.fullmatch(nonce)
                and approval['nonce'] == nonce and nonce != job.get('approval_nonce')
                and type(approval['actor']) is int and approval['actor'] > 0
                and type(approval['issued_at']) is int and type(approval['expires_at']) is int
                and approval['issued_at'] <= now < approval['expires_at']
                and 0 < approval['expires_at'] - approval['issued_at'] <= 300)
            require(type(binding) is dict and binding.get('plan_sha256') == plan['plan_sha256']
                    and isinstance(binding.get('candidate_record_sha256'), str) and HEX.fullmatch(binding['candidate_record_sha256'])
                    and isinstance(binding.get('candidate_subject_sha256'), str) and HEX.fullmatch(binding['candidate_subject_sha256'])
                    and job.get('release') == binding.get('candidate_record_sha256')
                    and binding.get('installation_id') == installation == plan['before']['installation_id']
                    == plan['after']['installation_id'] == approval['installation_id']
                    and binding.get('operation_id') == job.get('operation_id') == approval['operation_id']
                    and OPERATION.fullmatch(approval['operation_id'])
                    and approval['plan_sha256'] == plan['plan_sha256']
                    and digest({k: v for k, v in plan.items() if k != 'plan_sha256'}) == plan['plan_sha256'])
            journal = record(self.private / 'upgrade.json')
            require(journal.get('identity', {}).get('plan_sha256') == plan['plan_sha256']
                    and 'backup' in journal.get('steps', []) and not journal.get('recovery')
                    and not journal.get('recovered') and job.get('state') in ('applying', 'interrupted', 'completed')
                    and (job['state'] != 'interrupted' or job.get('operation') == 'applying')
                    and (job['state'] != 'completed' or journal.get('completed') is True))
            saved = self.state / 'operations' / (binding['operation_id'] + '.json')
            if job.get('operation_kind') is not None or saved.exists() or saved.is_symlink():
                operation = self.recovery_operation()
                require(operation['plan'] == plan and operation['binding'] == binding)
            previous = job.get('recovery_authorization', {})
            require(type(previous) is dict and previous.get('nonce') != nonce)
            authorization = {'schema': 'aiblue.community.recovery-authorization.v1',
                             'plan_sha256': plan['plan_sha256'], 'nonce': nonce,
                             'actor': approval['actor'], 'operation_id': approval['operation_id'],
                             'installation_id': installation, 'job_binding_sha256': digest(binding),
                             'authorized_at': now}
            job.pop('recovery_approval')
            job.update(state='applying', recovery_authorization=authorization)
            write(self.state / 'job.json', job)
            return authorization

    def validate_recovery(self, authorization):
        """Revalidate the consumed root approval, including revocation, in place."""
        with self.locked():
            job = record(self.state / 'job.json')
            installation, _ = self.identity()
            require(type(authorization) is dict and set(authorization) == {
                'schema', 'plan_sha256', 'nonce', 'actor', 'operation_id', 'installation_id',
                'job_binding_sha256', 'authorized_at'}
                and authorization['schema'] == 'aiblue.community.recovery-authorization.v1'
                and job.get('state') == 'applying' and job.get('recovery_authorization') == authorization
                and job.get('operation_id') == authorization['operation_id']
                and installation == authorization['installation_id']
                and digest(job.get('observation_binding')) == authorization['job_binding_sha256'])
            return authorization

    def complete_recovery(self, authorization):
        """Publish completion only after the existing host journal settled."""
        with self.locked():
            job = record(self.state / 'job.json')
            journal = record(self.private / 'upgrade.json')
            recovery = journal.get('recovery', {})
            installation, _ = self.identity()
            require(job.get('state') == 'applying' and job.get('recovery_authorization') == authorization
                    and authorization.get('installation_id') == installation
                    and job.get('operation_id') == authorization.get('operation_id')
                    and digest(job.get('observation_binding')) == authorization.get('job_binding_sha256')
                    and journal.get('identity', {}).get('plan_sha256') == authorization.get('plan_sha256')
                    and journal.get('recovered') is True
                    and recovery.get('approval_nonce') == authorization.get('nonce')
                    and recovery.get('inflight') is None and not recovery.get('failure')
                    and recovery.get('steps') == ['quiesce', 'restore', 'recovery_health',
                                                   'verify_recovery', 'reopen_recovery'])
            job.update(state='completed', operation='recovery')
            write(self.state / 'job.json', job)

    def context(self, phase):
        require(phase in ('check', 'before', 'after', 'recovery'))
        job = record(self.state / 'job.json')
        binding = job.get('observation_binding')
        require(type(binding) is dict and set(binding) == {
            'installation_id', 'operation_id', 'candidate_subject_sha256', 'candidate_record_sha256',
            'plan_sha256', 'intent_expires_at'})
        installation, environment = self.identity()
        require(binding['installation_id'] == installation and OPERATION.fullmatch(binding['operation_id'])
                and HEX.fullmatch(binding['candidate_subject_sha256']) and HEX.fullmatch(binding['candidate_record_sha256']))
        if phase == 'check':
            intent = job.get('observation_intent', {})
            require(job.get('state') not in ('applying', 'downloading') and binding['plan_sha256'] is None and type(binding['intent_expires_at']) is int
                    and int(time.time()) < binding['intent_expires_at']
                    and intent.get('operation_id') == binding['operation_id'])
        else:
            require(job.get('state') == 'applying' and job.get('operation_id') == binding['operation_id']
                    and HEX.fullmatch(binding.get('plan_sha256', ''))
                    and job.get('release') == binding['candidate_record_sha256'])
            saved = self.state / 'operations' / (binding['operation_id'] + '.json')
            if job.get('operation_kind') is not None or saved.exists() or saved.is_symlink():
                operation = record(saved)
                plan = operation['plan']
                require(operation['binding'] == binding
                        and operation['forward_approval_nonce'] == job['approval_nonce']
                        and operation['installation_environment_sha256'] == environment
                        and plan['plan_sha256'] == binding['plan_sha256']
                        and digest({key: value for key, value in plan.items() if key != 'plan_sha256'})
                        == binding['plan_sha256'])
                self.verify_saved_subject(job, operation)
            journal_path = self.private / 'upgrade.json'
            journal = record(journal_path) if journal_path.exists() else None
            same = journal is not None and journal.get('identity', {}).get('plan_sha256') == binding['plan_sha256']
            if phase == 'before':
                settled = journal is not None and (journal.get('recovered') or
                          (journal.get('completed') and not journal.get('recovery')))
                require(journal is None or settled or
                        (same and not journal.get('recovery') and 'switch' not in journal.get('steps', [])))
            elif phase == 'after':
                require(same and not journal.get('completed') and not journal.get('recovery')
                        and 'switch' in journal.get('steps', []))
            else:
                require(same and not journal.get('recovered')
                        and 'restore' in journal.get('recovery', {}).get('steps', []))
                authorization = job.get('recovery_authorization')
                require(type(authorization) is dict
                        and authorization.get('schema') == 'aiblue.community.recovery-authorization.v1'
                        and authorization.get('nonce') == journal['recovery'].get('approval_nonce')
                        and authorization.get('plan_sha256') == binding['plan_sha256']
                        and authorization.get('operation_id') == binding['operation_id']
                        and authorization.get('installation_id') == installation
                        and authorization.get('job_binding_sha256') == digest(binding))
        return {'schema': AUTHORIZATION, 'installation_id': installation,
                'operation_id': binding['operation_id'], 'phase': phase, 'purpose': PURPOSE,
                'candidate_subject_sha256': binding['candidate_subject_sha256'],
                'plan_sha256': binding['plan_sha256'],
                'origin': {'job_binding_sha256': digest(binding), 'installation_environment_sha256': environment}}

    @contextmanager
    def locked(self):
        # Independent authorization consumption lock avoids deadlocking a host
        # transaction that already holds upgrade.lock while awaiting the app.
        path = self.state / 'observation.lock'
        with os.fdopen(os.open(path, os.O_WRONLY | os.O_CREAT | os.O_NOFOLLOW, 0o600), 'w') as lock:
            info = os.fstat(lock.fileno())
            require(stat.S_ISREG(info.st_mode) and info.st_uid == os.geteuid() and not info.st_mode & 0o077)
            fcntl.flock(lock, fcntl.LOCK_EX)
            yield

    def issue(self, phase, ttl=120):
        require(type(ttl) is int and 1 <= ttl <= 300)
        with self.locked():
            claims = self.context(phase)
            issued = int(time.time())
            expires = issued + ttl
            if phase == 'check':
                expires = min(expires, record(self.state / 'job.json')['observation_binding']['intent_expires_at'])
            require(expires > issued)
            claims.update(issued_at=issued, expires_at=expires)
            capability = secrets.token_hex(32)
            write(self.state / ('observation-' + hashlib.sha256(capability.encode()).hexdigest() + '.json'),
                  {'authorization': claims, 'consumed': False})
            return {'schema': REQUEST, 'capability': capability, 'authorization': claims}

    def active(self, capability, consumed):
        """Caller holds the authorization lock for the entire check/update."""
        require(isinstance(capability, str) and HEX.fullmatch(capability))
        path = self.state / ('observation-' + hashlib.sha256(capability.encode()).hexdigest() + '.json')
        saved = record(path)
        claims = saved['authorization']
        now = int(time.time())
        require(saved.get('consumed') is consumed and type(claims['issued_at']) is int
                and type(claims['expires_at']) is int and claims['issued_at'] <= now < claims['expires_at']
                and 0 < claims['expires_at'] - claims['issued_at'] <= 300)
        current = self.context(claims['phase'])
        require({key: value for key, value in claims.items() if key not in ('issued_at', 'expires_at')} == current)
        return path, saved

    def consume(self, capability):
        with self.locked():
            path, saved = self.active(capability, consumed=False)
            # Durable consumption precedes returning authority to PHP. Restart,
            # replay or a second process cannot reuse this permit.
            saved['consumed'] = True
            write(path, saved)
            return {'authorized': True, 'authorization': saved['authorization']}

    def validate(self, capability):
        """Check an already consumed lease without starting another observation."""
        with self.locked():
            _, saved = self.active(capability, consumed=True)
            return {'active': True, 'authorization': saved['authorization']}
