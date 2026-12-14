"""Single-host Community upgrade backend. Fixed commands only; no builds or AI calls.

Supported edges require verified Compose descriptors, pinned PostgreSQL,
explicit component compatibility, signed target and signed compatibility.
Do not use this backend for the full/private pilot descriptor.
"""
import hashlib
from copy import deepcopy
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import tarfile
import tempfile
import time
import uuid
import communityctl
import community_package_provenance as package
from community_observation import execution_predecessor
from community_upgrade import write
from community_compatibility import check
from provenance import Failure

DESCRIPTORS = ('compose.community.yaml', 'compose.community-setup.yaml', 'init-postgres.sh')


def verify_billing_first_delivery(call, compose, plan, approval):
    subject = plan['eligibility']
    before = plan['before']
    entry = plan['after']['extensions'][subject['sku']]
    if (plan['operation'] != 'extension-install' or subject['sku'] != 'official.billing'
            or entry['active'] is not False or entry['payload_sha256'] != subject['payload_sha256']
            or type(approval) is not bytes or not 0 < len(approval) <= 65536):
        raise ValueError('Authenticated first-delivery custody required')
    request = {'installation_id': before['installation_id'], 'plan_sha256': plan['plan_sha256'],
               'source_sha': before['source_sha'], 'platform_package_sha256': before['package_sha256'],
               'sku': subject['sku'], 'version': subject['version'], 'manifest_sha256': entry['manifest_sha256'],
               'payload_sha256': entry['payload_sha256'], 'approval': approval.decode('utf-8')}
    data = json.dumps(request, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode('utf-8')
    if len(data) > 8192:
        raise ValueError('First-delivery approval exceeds the native command limit')
    result = call(compose + ['exec', '-T', '--user', '82:82', 'app', 'php', 'artisan',
                            'billing:verify-first-delivery', '--no-interaction'], data=data)
    if result != b'billing_first_delivery_allowed\n':
        raise ValueError('First-delivery authority rejected')


SCOPED_FIRST_DELIVERY = {
    'official.castia-ct': ('0.1.0', 'castia:verify-first-delivery', b'castia_first_delivery_allowed\n'),
    'official.vertical-crm': ('0.2.0', 'crm:verify-first-delivery', b'crm_first_delivery_allowed\n'),
}


def scoped_first_delivery(plan):
    subject = plan.get('eligibility')
    if plan.get('operation') != 'extension-install' or type(subject) is not dict:
        return None
    sku = subject.get('sku')
    policy = SCOPED_FIRST_DELIVERY.get(sku) if isinstance(sku, str) else None
    return sku if policy is not None and subject.get('version') == policy[0] else None


def verify_castia_first_delivery(call, compose, plan, approval):
    if scoped_first_delivery(plan) != 'official.castia-ct':
        raise ValueError('Exact CASTIA first delivery required')
    return verify_scoped_first_delivery(call, compose, plan, approval)


def verify_scoped_first_delivery(call, compose, plan, approval):
    from community_update_plan import bound_plan, inventory

    subject = plan['eligibility']
    before, after = plan['before'], plan['after']
    inventory(before)
    inventory(after)
    sku = scoped_first_delivery(plan)
    if sku is None:
        raise ValueError('Exact scoped extension first delivery required')
    version, command, expected = SCOPED_FIRST_DELIVERY[sku]
    entry = after['extensions'].get(sku)
    if (entry is None or entry['version'] != version or entry['active'] is not False
            or entry['payload_sha256'] != subject['payload_sha256']
            or sku in before['extensions']
            or {k: v for k, v in after.items() if k != 'extensions'} != {k: v for k, v in before.items() if k != 'extensions'}
            or {k: v for k, v in after['extensions'].items() if k != sku} != before['extensions']
            or plan != bound_plan('extension-install', before, after, 'coordinated-restore', eligibility=subject)
            or type(approval) is not bytes or not 0 < len(approval) <= 65536):
        raise ValueError('Exact inactive extension first delivery with coordinated recovery required')
    request = {'installation_id': before['installation_id'], 'plan_sha256': plan['plan_sha256'],
               'source_sha': before['source_sha'], 'platform_package_sha256': before['package_sha256'],
               'sku': subject['sku'], 'version': subject['version'], 'manifest_sha256': entry['manifest_sha256'],
               'payload_sha256': entry['payload_sha256'], 'rights_sha256': entry['rights_sha256'],
               'approval': approval.decode('utf-8')}
    data = json.dumps(request, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode('utf-8')
    if len(data) > 131072:
        raise ValueError('Extension first-delivery native input limit exceeded')
    result = call(compose + ['exec', '-T', '--user', '82:82', 'app', 'php', 'artisan',
                            command, '--no-interaction'], data=data)
    if result != expected:
        raise ValueError('Extension first-delivery authority rejected')


class DockerUpgrade:
    platform_edition = 'community'

    def __init__(self, current, target, record, fingerprint, proof, workspace, reconcile=False, observation_state=None):
        self.current, self.target = Path(current).resolve(), Path(target).resolve()
        self.record, self.fingerprint, self.proof = Path(record), fingerprint, proof
        self.private = self.current / '.aiblue-install'
        self.work = Path(workspace).resolve()
        if self.private == self.work or self.private in self.work.parents: raise ValueError('Backup workspace must be outside private configuration')
        self.reconcile = reconcile
        self.observation_permits = None
        if observation_state is not None:
            from community_observation import ObservationPermits
            self.observation_permits = ObservationPermits(self.current, observation_state)
        marker = self.private / 'current-release.json'
        active = json.loads(marker.read_text()) if marker.exists() else {}
        # The staged old package is retained across upgrades, including the original
        # descriptors and host settings. An interrupted last step uses the old edge.
        self.old_root = self.current
        if active.get('source_sha') == self.proof['from_source']:
            self.old_root = Path(active['package'])
            package.verify(self.old_root, Path(active['signature_record']), self.proof['from_source'], self.fingerprint)
        self.old = json.loads((self.old_root / 'community-installation.json').read_text())
        self.new = json.loads((self.target / 'community-installation.json').read_text())
        self.bootstrap = json.loads((self.private / 'bootstrap.json').read_text())
        self.base = communityctl.compose(self.current)
        self.next = communityctl.compose(self.current, active=False) + ['-f', str(self.work / 'images.json')]

    def call(self, args, data=None):
        r = subprocess.run(args, input=data, capture_output=True, cwd=self.current)
        if r.returncode:
            reason='private_command_failure'
            if b'Permission denied' in r.stderr: reason='private_filesystem_permission_denied'
            if b'Could not open input file' in r.stdout: reason='required_script_unavailable'
            raise RuntimeError('Upgrade command failed ('+reason+'); private output withheld. Installation remains in maintenance.')
        return r.stdout

    def sql(self, query, database='aiblue_platform'):
        return self.call(self.base+['exec','-T','postgres','psql','-U','platform_migrator','-d',database,'-At','-v','ON_ERROR_STOP=1','-c',query])

    def verify_target(self):
        return package.verify(self.target,self.record,self.new['source_sha'],self.fingerprint)

    def bind_platform_observation(self, installed_record, mapping):
        """Bind retained signature records, not declared platform identities.

        The root coordinator obtains these paths from its authenticated release
        custody. This binding does not grant native execution authority.
        """
        from community_independent_upgrade import SignedCommunityEdge, SignedPlatformBaseline
        if not isinstance(mapping, (SignedCommunityEdge, SignedPlatformBaseline)):
            raise ValueError('Authenticated platform mapping input required')
        inputs = (Path(installed_record), mapping)
        previous = getattr(self, 'platform_observation_inputs', None)
        if previous is not None and previous != inputs:
            raise ValueError('Platform observation custody cannot be rebound')
        # Validate both packages before publishing the binding. Neither the
        # current marker nor plan.before/after supplies an ABI or manifest SHA.
        before = self._read_platform_subject(self.old_root, inputs[0], mapping)
        after = self._read_platform_subject(self.target, self.record, mapping)
        if (before.edge_sha256, before.baseline_sha256) != (after.edge_sha256, after.baseline_sha256):
            raise ValueError('Platform mapping changed during custody binding')
        if before.baseline_sha256 is not None and (before.state != after.state or before.images != after.images):
            raise ValueError('A signed baseline cannot change the platform package')
        pins = {'before': before.state, 'after': after.state, 'edge_sha256': before.edge_sha256,
                'baseline_sha256': before.baseline_sha256}
        if previous is not None and getattr(self, 'platform_observation_pins', None) != pins:
            raise ValueError('Platform observation subjects cannot be rebound')
        self.platform_observation_inputs = inputs
        self.platform_observation_pins = deepcopy(pins)
        return {'before': dict(before.state), 'after': dict(after.state)}

    def _read_platform_subject(self, root, record, mapping):
        from community_independent_upgrade import SignedPlatformBaseline
        from community_platform_observation import authenticated_baseline

        if isinstance(mapping, SignedPlatformBaseline):
            return authenticated_baseline(root, record, mapping.record, mapping.signature,
                                          mapping.public_key, self.fingerprint, edition=self.platform_edition)
        return self._platform_subject(root, record, mapping)

    def _platform_subject(self, root, record, edge):
        from community_platform_observation import authenticated_platform
        return authenticated_platform(root, record, edge.record, edge.signature,
                                      edge.public_key, self.fingerprint)

    def platform_state(self, phase):
        """Read the authenticated package projection for an inventory join.

        The separate live reader must still verify the actual container/image
        and application state; this method alone is never native acceptance.
        """
        return dict(self._bound_platform_subject(phase).state)

    def _bound_platform_subject(self, phase):
        if phase not in ('check', 'before', 'after', 'recovery', 'recovered'):
            raise ValueError('Exact platform observation phase required')
        inputs = getattr(self, 'platform_observation_inputs', None)
        if inputs is None:
            raise ValueError('Installed signed platform subjects are not bound')
        record, mapping = inputs
        side = 'after' if phase == 'after' else 'before'
        subject = (self._read_platform_subject(self.target, self.record, mapping) if side == 'after'
                   else self._read_platform_subject(self.old_root, record, mapping))
        pins = self.platform_observation_pins
        if (subject.state, subject.edge_sha256, subject.baseline_sha256) != (
                pins[side], pins['edge_sha256'], pins['baseline_sha256']):
            raise ValueError('Authenticated platform subjects changed after binding')
        return subject

    def verify_release_compatibility(self, installed):
        plan = getattr(self, 'runtime_plan', None)
        if plan is None:
            check(self.proof, {**self.old, **installed}, self.new)
            return

        from community_observation import digest
        from community_update_plan import platform, require

        require(digest({key: value for key, value in plan.items() if key != 'plan_sha256'})
                == plan['plan_sha256'], 'Independent plan changed before compatibility verification')
        before = self._bound_platform_subject('before')
        after = self._bound_platform_subject('after')
        require(before.state == platform(plan['before']) and after.state == platform(plan['after']),
                'Authenticated platform differs from the independent plan')
        operation = plan['operation']
        if operation == 'community-update':
            require(before.edge_sha256 is not None and before.edge_sha256 == after.edge_sha256
                    == plan['edge_sha256'] and before.endpoint == 'from' and after.endpoint == 'to',
                    'Signed platform edge differs from Apply')
        else:
            require(operation in ('extension-install', 'extension-update', 'extension-bulk-update')
                    and plan['edge_sha256'] is None and before.state == after.state
                    and before.images == after.images, 'Independent extension operation changed the platform')

    def bind_observation_packages(self, plan, packages):
        """Select only the signed packages admitted by the existing transaction."""
        from community_extension_payload import Package
        if getattr(self, 'runtime_plan', None) != plan or type(packages) is not dict:
            raise ValueError('Approved observation plan and authenticated packages required')
        selected = {}
        for side in ('before', 'after'):
            selected[side] = {}
            for sku, entry in plan[side]['extensions'].items():
                item = packages.get(entry['manifest_sha256'])
                if (not isinstance(item, Package) or item.manifest_sha256 != entry['manifest_sha256']
                        or item.payload.sha256 != entry['payload_sha256']):
                    raise ValueError('Installed observation package subject differs')
                selected[side][sku] = item
        previous = getattr(self, 'observation_packages', None)
        if previous is not None and previous != selected:
            raise ValueError('Observation package custody cannot be rebound')
        self.observation_packages = deepcopy(selected)

    def observe_inventory(self, phase):
        """Read an admitted stage through the actual Docker/app boundary.

        Later stage records must be bound by the transaction before this method
        may accept them. Their absence is a gate, never a planned-state fallback.
        """
        from community_observation import record
        from community_platform_observation import observe_composition
        if phase not in ('before', 'after', 'recovered'):
            raise ValueError('Stage-specific switched or restored composition is not bound')
        if phase == 'after' and not hasattr(self, 'after_observation'):
            raise ValueError('Switched composition observation is not bound')
        if phase == 'recovered' and not hasattr(self, 'recovery_observation'):
            raise ValueError('Restored composition readback is not bound')
        if self.observation_permits is None or not hasattr(self, 'observation_packages'):
            raise ValueError('Authenticated host and package observation custody required')
        permit_phase = 'recovery' if phase == 'recovered' else phase
        context = self.observation_permits.context(permit_phase)
        if (context['plan_sha256'] != self.runtime_plan['plan_sha256']
                or context['installation_id'] != self.runtime_plan['before']['installation_id']):
            raise ValueError('Installed observation differs from active host operation')
        if record(execution_predecessor(self.work, self.private)).get('inventory') != self.runtime_plan['before']:
            raise ValueError('Protected predecessor inventory differs from approved operation')
        if phase == 'after':
            self.verify_composition(self.runtime_plan)
            if (hashlib.sha256(self.after_observation.read_bytes()).hexdigest() != self.after_observation_sha256
                    or record(self.after_observation).get('inventory') != self.runtime_plan['after']):
                raise ValueError('Switched observation custody changed')
            stopped = () if self.runtime_prepared else tuple(s for s in self.runtime_services if s != 'app')
            result = observe_composition(self.after_observation, self.target,
                        lambda: self._bound_platform_subject('after'), self.observation_packages['after'],
                        self.call, lambda: self.application_state('after'), project=self.bootstrap['project'],
                        runtime_services=self.runtime_services, stopped=stopped, env_file=self.private / 'compose.env')
            self.verify_composition(self.runtime_plan)
            if self.observation_permits.context('after') != context:
                raise ValueError('Host forward authority changed during inventory readback')
            return self._accept_inventory_observation('after', result)
        if phase == 'recovered':
            self.verify_recovered_composition(self.runtime_plan)
            result = observe_composition(self.recovery_observation, self.old_root,
                        lambda: self._bound_platform_subject('recovered'), self.observation_packages['before'],
                        self.call, lambda: self.application_state('recovered'), project=self.bootstrap['project'],
                        runtime_services=self.runtime_services, stopped=('edge',), env_file=self.private / 'compose.env')
            self.verify_recovered_composition(self.runtime_plan)
            if self.observation_permits.context(permit_phase) != context:
                raise ValueError('Host recovery authority changed during inventory readback')
            return self._accept_inventory_observation('recovered', result)
        journal_path = self.private / 'upgrade.json'
        journal = record(journal_path) if journal_path.exists() else {}
        quiescent = (journal.get('identity', {}).get('plan_sha256') == self.runtime_plan['plan_sha256']
                     and not journal.get('completed') and not journal.get('recovered')
                     and 'quiesce' in journal.get('steps', []))
        stopped = tuple(s for s in self.runtime_services if s != 'app') if quiescent else ()
        result = observe_composition(execution_predecessor(self.work, self.private), self.old_root,
                    lambda: self._bound_platform_subject('before'), self.observation_packages['before'],
                    self.call, lambda: self.application_state('before'), project=self.bootstrap['project'],
                    runtime_services=self.runtime_services, stopped=stopped, env_file=self.private / 'compose.env')
        if self.observation_permits.context('before') != context:
            raise ValueError('Host observation authority changed during inventory readback')
        return self._accept_inventory_observation('before', result)

    def _accept_inventory_observation(self, phase, result):
        """Persist the FULL verified composition using its already-consumed lease.

        The app snapshot alone is not an accepted mounted/image composition.
        No second permit is minted and no private preservation target is stored.
        """
        from community_observation_receipts import accept_result
        permit_phase = 'recovery' if phase == 'recovered' else phase
        lease = getattr(self, 'application_observation_leases', {}).get(permit_phase)
        if self.observation_permits is None or lease is None:
            raise ValueError('Original consumed application observation lease required')
        reference = accept_result(self.observation_permits, lease['capability'], result)
        del self.application_observation_leases[permit_phase]
        if not hasattr(self, 'inventory_observation_refs'):
            self.inventory_observation_refs = {}
        self.inventory_observation_refs[phase] = reference
        return result

    def accepted_observation(self, plan, phase):
        reference = getattr(self, 'inventory_observation_refs', {}).get(phase)
        self.verify_accepted_observation(plan, phase, reference)
        return reference

    def verify_accepted_observation(self, plan, phase, reference):
        from community_observation_receipts import read_result
        from community_update_plan import verify_observed
        if (phase not in ('before', 'after', 'recovered') or reference is None
                or self.observation_permits is None or self.runtime_plan != plan
                or getattr(self, 'inventory_observation_refs', {}).get(phase) != reference):
            raise ValueError('Accepted observation for the current phase required')
        permit_phase = 'recovery' if phase == 'recovered' else phase
        inventory, _, _ = read_result(self.observation_permits, reference, permit_phase,
                                     current_phase=permit_phase, fresh=True)
        verify_observed(plan['after' if phase == 'after' else 'before'], inventory)

    def verify_descriptors(self):
        for name in DESCRIPTORS:
            old = (self.current / 'docker/production' / name).read_bytes()
            new = (self.target / 'docker/production' / name).read_bytes()
            if old == new:
                continue
            # Offline Compose verified this exact edge across all 18 services.
            # The admitted change only makes the egress default explicit.
            castia_edge = (getattr(self, 'signed_preservation_sha256', None) is not None
                           and self.old['source_sha'] == '8f53ebb05743380614a93be3fd8125c37c545f0a'
                           and self.new['source_sha'] == '7d44898911aee51ac665305973446ebc4d45f6d1'
                           and name == 'compose.community.yaml'
                           and hashlib.sha256(old).hexdigest() == '9c1e3db0af24dc474f72fd250101d954e580da6401769a053cbe38bf22cd11b9'
                           and hashlib.sha256(new).hexdigest() == 'c6ba02dc68473288df8add226824b744d0361119038f5ced7ad38e0156cd29e4')
            if not castia_edge:
                raise ValueError('Descriptor/database transition requires separate acceptance')

    def preflight(self):
        if os.environ.get('DOCKER_HOST') or not self.call(['docker','context','inspect','--format','{{.Endpoints.docker.Host}}']).decode().strip().startswith('unix://'):
            raise ValueError('Intended local Docker socket required')
        self.verify_target()
        if hasattr(self, 'runtime_plan'):
            self.prepare_preservation()
        if not (self.private/'operational.json').is_file(): raise ValueError('Installed, sealed Community required')
        self.verify_descriptors()
        rendered=json.loads(self.call(self.base+['config','--format','json']))
        if rendered['services']['app'].get('platform')!='linux/amd64': raise ValueError('Native AMD64 descriptor required')
        self.inventory = self.installed_inventory()
        self.verify_release_compatibility(self.inventory)
        write(self.work/'component-inventory.json',self.inventory)
        old_images = communityctl.loaded_images(self.old_root, self.old)
        for service,key in [('app','runtime'),('web','web')]:
            cid=self.call(self.base+['ps','-q',service]).decode().strip()
            image=self.call(['docker','inspect',cid,'--format','{{.Image}}']).decode().strip()
            if image!=old_images[key]: raise ValueError('Running image drift')
        if (self.current/'.env').read_bytes()!=(self.private/'compose.env').read_bytes(): raise ValueError('Compose configuration drift')
        database_bytes = int(self.sql('SELECT pg_database_size(current_database())').strip())
        storage_bytes = int(self.call(self.base + ['exec', '-T', 'app', 'du', '-sb',
                                                   '/var/www/html/storage']).split()[0])
        image_bytes = (self.target / 'pilot-images.tar.gz').stat().st_size
        recovery_bytes = (database_bytes + storage_bytes) * 6
        required = 8 * 1024**3 + image_bytes + recovery_bytes
        docker_root = Path(self.call(['docker', 'info', '--format', '{{.DockerRootDir}}']).decode().strip())
        if shutil.disk_usage(self.work).free < required or shutil.disk_usage(docker_root).free < required:
            raise ValueError('Insufficient disk for staging, backup and isolated restore')

    def authorize_extension(self, subject):
        from community_update_public import Unavailable

        plan = getattr(self, 'runtime_plan', {})
        operation = plan.get('operation')
        eligibility = plan.get('eligibility')
        selected = eligibility if operation == 'extension-bulk-update' else [eligibility]
        scoped_sku = scoped_first_delivery(plan)
        if (operation not in ('extension-install', 'extension-update', 'extension-bulk-update')
                or type(subject) is not dict or type(selected) is not list
                or subject not in selected
                or not (subject.get('sku') == 'official.billing'
                        or (scoped_sku is not None and scoped_sku == subject.get('sku')))
                or self.observation_permits is None):
            raise Unavailable('entitlement_authority_unavailable')

        # The planner already authenticated the package and the transaction
        # observed the predecessor. Each operation has its own authority.
        context = self.observation_permits.context('before')
        if (context['plan_sha256'] != plan['plan_sha256']
                or context['installation_id'] != plan['before']['installation_id']):
            raise Unavailable('entitlement_authority_unavailable')
        try:
            if operation == 'extension-install':
                if scoped_sku is not None:
                    verify_scoped_first_delivery(self.call, self.base, plan, getattr(self, 'first_delivery_approval', None))
                    return
                verify_billing_first_delivery(self.call, self.base, plan, getattr(self, 'first_delivery_approval', None))
                return
            data = json.dumps(subject, sort_keys=True, separators=(',', ':')).encode()
            result = self.call(self.base + ['exec', '-T', '--user', '82:82', 'app', 'php', 'artisan',
                'billing:verify-update', '--independent-publication', '--no-interaction'], data=data)
        except (RuntimeError, OSError, ValueError, KeyError, TypeError, Failure):
            raise Unavailable('entitlement_authority_unavailable') from None
        if result != b'billing_update_allowed\n':
            raise Unavailable('entitlement_authority_unavailable')

    def authorize_operation(self, plan, approval_nonce):
        if self.observation_permits is None:
            raise ValueError('Authenticated host observation state required')
        self.verify_target()
        self.observation_permits.bind_plan(plan, approval_nonce, workspace=self.work)
        self.runtime_plan = plan

    def authorize_recovery(self, plan, recovery_nonce):
        if self.observation_permits is None:
            raise ValueError('Authenticated host recovery state required')
        self.recovery_authorization = self.observation_permits.authorize_recovery(plan, recovery_nonce)
        self.runtime_plan, self.recovery_nonce = plan, recovery_nonce

    def recovery_preflight(self, plan):
        from community_recovery_preflight import authenticate_checkpoint
        from community_persistent_recovery import variants, window
        window(self)
        result = authenticate_checkpoint(self, plan)
        self._recovery_image = self.backup_runtime()
        variants(self)
        return result

    def recovery_image(self):
        from community_observation import record
        image = getattr(self, '_recovery_image', None)
        if image is None or record(self.work / 'backup-receipt.json').get('backup_runtime_image') != image:
            raise ValueError('Original authenticated recovery image required')
        return image

    def stream_private(self, args, source):
        from community_persistent_recovery import stream_command
        return stream_command(self, args, source)

    def application_state(self, phase):
        from community_runtime_composition import read_application_state
        if self.observation_permits is None:
            raise ValueError('Authenticated host observation state required')
        phase = 'recovery' if phase == 'recovered' else phase
        permit = self.observation_permits.issue(phase)
        if phase == 'recovery':
            if not hasattr(self, 'recovery_base'):
                raise ValueError('Restored observation descriptor is not bound')
            compose = self.recovery_base
        else:
            compose = self.base if phase in ('check', 'before') else self.next
        result = read_application_state(self.call, compose, permit,
                                        credential_path=self.private / 'pg-installed-state-password')
        # Revalidate under the same host ledger lock before admitting any DTO.
        self.observation_permits.validate(permit['capability'])
        if not hasattr(self, 'application_observation_leases'):
            self.application_observation_leases = {}
        self.application_observation_leases[phase] = permit
        if not hasattr(self, 'preservation_snapshots'):
            self.preservation_snapshots = {}
        self.preservation_snapshots[phase] = result
        return result

    def prepare_preservation(self, *, stopped=()):
        from community_preservation import admit, capture_subjects
        if self.observation_permits is None:
            raise ValueError('Authenticated host preservation authority required')
        snapshot = getattr(self, 'preservation_snapshots', {}).get('before')
        if not isinstance(snapshot, dict):
            raise ValueError('Complete predecessor footprint observation required')
        context = self.observation_permits.context('before')
        current = admit(self.private, context, snapshot, self.runtime_services, self.call,
                        expected_inventory=self.runtime_plan['before'], stopped=stopped,
                        composition_path=execution_predecessor(self.work, self.private))
        expected = getattr(self, 'signed_preservation_sha256', None)
        if expected is not None and expected != current.record_sha256:
            raise ValueError('Signed preservation authority changed before capture')
        if set(current.processes) != set(self.runtime_services):
            raise ValueError('Recoverable original runtime process admission required')
        capture_subjects(current, durable=True)
        previous = getattr(self, 'preservation_admission', None)
        if previous is not None and (previous.record_sha256 != current.record_sha256
                or previous.composition_sha256 != current.composition_sha256 or previous.context != current.context):
            raise ValueError('Preservation authority changed during transaction')
        self.preservation_admission = current
        return current

    def capture_private_stream(self, args, path):
        # Called only with coordinator-generated fixed commands and private paths.
        fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
        with os.fdopen(fd, 'wb') as out:
            result = subprocess.run(args, stdout=out, stderr=subprocess.DEVNULL, cwd=self.current)
            out.flush()
            os.fsync(out.fileno())
        if result.returncode:
            raise RuntimeError('Private checkpoint stream failed; maintenance remains enabled')

    def capture_configuration(self):
        from community_preservation import capture_caches
        admission = self.prepare_preservation()
        self.preservation_captures = capture_caches(
            admission, self.base, self.capture_private_stream, self.work / 'configuration-checkpoint')

    def _assert_recovery_context(self, plan, admission, *, phase='restore'):
        """Recheck the same protected job/nonce/installation before publication."""
        from community_observation import digest, record
        from community_preservation import Admission
        dependencies = {'quiesce': None, 'restore': 'quiesce', 'recovery_health': 'restore',
                        'verify_recovery': 'recovery_health', 'reopen_recovery': 'verify_recovery'}
        if phase not in dependencies or self.observation_permits is None or not getattr(self, 'recovery_nonce', None) or not isinstance(admission, Admission) or not getattr(self, 'recovery_authorization', None):
            raise ValueError('Explicit authenticated recovery authority required')
        self.observation_permits.validate_recovery(self.recovery_authorization)
        journal = record(self.private / 'upgrade.json')
        recovery = journal.get('recovery', {})
        if (not isinstance(recovery, dict) or self.runtime_plan != plan or journal.get('identity', {}).get('plan_sha256') != plan['plan_sha256']
                or journal.get('recovered') or 'backup' not in journal.get('steps', [])
                or recovery.get('approval_nonce') != self.recovery_nonce or recovery.get('inflight') != phase
                or (dependencies[phase] is not None and dependencies[phase] not in recovery.get('steps', []))):
            raise ValueError('Exact approved inflight restoration required')
        job = record(self.observation_permits.state / 'job.json')
        binding = job.get('observation_binding', {})
        if (not isinstance(binding, dict) or job.get('state') != 'applying' or binding.get('plan_sha256') != plan['plan_sha256']
                or digest(binding) != admission.context['origin'].get('job_binding_sha256')):
            raise ValueError('Recovery observation binding changed')
        installation, environment = self.observation_permits.identity()
        if (installation != plan['before']['installation_id'] or installation != admission.context['installation_id']
                or environment != admission.context['origin']['installation_environment_sha256']
                or admission.context['plan_sha256'] != plan['plan_sha256']):
            raise ValueError('Recovery installation or configuration differs')

    def prepare_recovery_configuration(self, plan, admission):
        """Stage seeds only inside the one explicitly approved restore step."""
        from community_observation import record
        from community_recovery_bootstrap import materialize_recovery_bootstrap, verified_checkpoint
        self._assert_recovery_context(plan, admission)
        receipt = record(self.work / 'backup-receipt.json')
        expected = receipt.get('preservation_manifest_sha256')
        checkpoint = verified_checkpoint(self.work, receipt)
        root, overlay, seeds = materialize_recovery_bootstrap(
            admission, checkpoint, expected, self.work)
        self.recovery_runtime_root, self.recovery_runtime_overlay, self.recovery_seeds = root, overlay, seeds
        self.recovery_original_admission = admission
        return overlay

    def bind_recovery_composition(self, plan, root, registry, overlay, packages):
        """Stage the exact BEFORE packages under the same recovery transaction."""
        from community_compatibility import bounded, unique_fields
        from community_runtime_composition import verify_package_files
        if self.runtime_plan != plan or set(overlay.get('services', {})) != set(self.runtime_services):
            raise ValueError('Recovery package composition differs from approved plan')
        root, registry = Path(root), Path(registry)
        if root.resolve() != root or root.parent != self.work or registry != root.with_suffix('.registry.json'):
            raise ValueError('Unbound recovery package workspace')
        expected = plan['before']['extensions']
        if set(packages) != set(expected) or any(
                packages[sku].manifest_sha256 != item['manifest_sha256']
                or packages[sku].payload.sha256 != item['payload_sha256'] for sku, item in expected.items()):
            raise ValueError('Recovery packages differ from authenticated predecessor')
        verify_package_files(root, packages)
        raw = bounded(registry)
        state = json.loads(raw, object_pairs_hook=unique_fields)
        if state.get('plan_sha256') != plan['plan_sha256'] or state.get('extensions') != expected:
            raise ValueError('Recovery registry differs from authenticated predecessor')
        self.recovery_package_binding = (root, registry, hashlib.sha256(raw).hexdigest(), deepcopy(overlay), packages)

    def bind_recovery_runtime(self, plan):
        """Select a single combined descriptor while restore remains inflight.

        It is not a cold boot or ingress release. The native inverse must restore
        data, use this descriptor, and finish readbacks before it can reopen.
        """
        from community_docker_inventory import composition_record
        from community_observation import private_bytes
        from community_recovery_bootstrap import bind_recovery_descriptor
        from community_runtime_composition import verify_package_files
        if not hasattr(self, 'recovery_package_binding') or not hasattr(self, 'recovery_original_admission'):
            raise ValueError('Verified predecessor packages and configuration seeds required')
        admission = self.recovery_original_admission
        self._assert_recovery_context(plan, admission)
        root, registry, digest, overlay, packages = self.recovery_package_binding
        verify_package_files(root, packages)
        if registry.is_symlink() or hashlib.sha256(registry.read_bytes()).hexdigest() != digest:
            raise ValueError('Recovery package registry changed')
        path = execution_predecessor(self.work, self.private)
        composition = composition_record(path)
        if (composition['inventory'] != plan['before']
                or hashlib.sha256(private_bytes(path)).hexdigest() != admission.composition_sha256):
            raise ValueError('Authenticated predecessor composition changed')
        descriptor = self.work / 'recovery-images.json'
        digest = bind_recovery_descriptor(descriptor, registry, overlay, composition['services'], plan,
                                          self.recovery_runtime_overlay, self.recovery_seeds)
        self.recovery_descriptor, self.recovery_descriptor_sha256 = descriptor, digest
        write(self.work / 'recovery-runtime-binding.json', {
            'schema': 'aiblue.community.recovery-runtime-binding.v1', 'plan_sha256': plan['plan_sha256'],
            'installation_id': plan['before']['installation_id'], 'descriptor_sha256': digest,
            'composition_sha256': admission.composition_sha256,
            'seed_manifest_sha256': {s: v['manifest_sha256'] for s, v in self.recovery_seeds.items()},
            'native_ready': False})
        self._bind_recovery_observation(plan)
        return descriptor

    def _recovery_observation_value(self, plan):
        from community_docker_inventory import SCHEMA_V2, active_paths, composition_record, descriptor_files
        from community_observation import private_bytes
        from community_recovery_bootstrap import recovery_descriptor_value
        from community_runtime_composition import verify_package_files
        admission = self.recovery_original_admission
        composition = composition_record(execution_predecessor(self.work, self.private))
        if (composition['inventory'] != plan['before']
                or hashlib.sha256(private_bytes(execution_predecessor(self.work, self.private))).hexdigest() != admission.composition_sha256):
            raise ValueError('Original recovery composition custody changed')
        root, registry, digest, overlay, packages = self.recovery_package_binding
        verify_package_files(root, packages)
        if hashlib.sha256(registry.read_bytes()).hexdigest() != digest:
            raise ValueError('Original recovery package registry changed')
        expected = recovery_descriptor_value(self.recovery_descriptor, registry, overlay, composition['services'],
                                             plan, self.recovery_runtime_overlay, self.recovery_seeds)
        raw = private_bytes(self.recovery_descriptor)
        if (hashlib.sha256(raw).hexdigest() != self.recovery_descriptor_sha256
                or json.loads(raw) != expected):
            raise ValueError('Combined recovery descriptor changed')
        files = [*deepcopy(composition['descriptors']),
                 {'path': str(self.recovery_descriptor), 'sha256': self.recovery_descriptor_sha256}]
        paths = [*active_paths(composition), str(self.recovery_descriptor)]
        chains = {s: (paths if s not in ('edge', 'postgres')
                       else descriptor_files(composition, s).split(',')) for s in composition['services']}
        return {**deepcopy(composition), 'schema': SCHEMA_V2, 'descriptors': files,
                'active_descriptors': paths, 'service_descriptors': chains}

    def _bind_recovery_observation(self, plan):
        expected = self._recovery_observation_value(plan)
        destination = self.work / 'recovery-observation.json'
        if destination.exists() or destination.is_symlink():
            raise ValueError('Existing recovery observation requires reconciliation')
        write(destination, expected)
        self.recovery_observation = destination
        self.recovery_observation_sha256 = hashlib.sha256(destination.read_bytes()).hexdigest()
        self.recovery_base = ['docker', 'compose', '--env-file', str(self.private / 'compose.env'),
                              '-p', expected['project']]
        for path in expected['active_descriptors']:
            self.recovery_base.extend(['-f', path])

    def verify_recovered_composition(self, plan):
        """Read only; full inverse and health remain separate mandatory phases."""
        from community_docker_inventory import SCHEMA_V2, composition_record, descriptor_files
        from community_observation import private_bytes, record
        from community_recovery_bootstrap import verify_prepared_runtimes
        if not hasattr(self, 'recovery_observation'):
            raise ValueError('Restored composition readback is not bound')
        journal = record(self.private / 'upgrade.json')
        phase = journal.get('recovery', {}).get('inflight')
        if phase not in ('recovery_health', 'verify_recovery', 'reopen_recovery'):
            raise ValueError('Recovery health or verification phase required')
        self._assert_recovery_context(plan, self.recovery_original_admission, phase=phase)
        if (hashlib.sha256(private_bytes(self.recovery_observation)).hexdigest() != self.recovery_observation_sha256
                or composition_record(self.recovery_observation) != self._recovery_observation_value(plan)):
            raise ValueError('Restored observation differs from the original custody')
        result = verify_prepared_runtimes(self.recovery_observation, self.call,
                                         self.recovery_original_admission, self.recovery_seeds,
                                         env_file=self.private / 'compose.env')
        self._assert_recovery_context(plan, self.recovery_original_admission, phase=phase)
        return result

    @property
    def runtime_services(self):
        return ('app', *communityctl.WORKERS)

    def bind_composition(self, plan, candidate, registrations):
        if (plan['before']['source_sha'] != self.old['source_sha']
                or plan['after']['source_sha'] != self.new['source_sha']):
            raise ValueError('Runtime composition differs from verified platform edge')
        self.runtime_plan = plan
        self.runtime_root = candidate

    def bind_runtime(self, plan, registry, overlay):
        from community_runtime_composition import bind_runtime_descriptor
        if self.runtime_plan != plan or set(overlay['services']) != set(self.runtime_services):
            raise ValueError('Runtime binding differs from authenticated composition')
        self.verify_target()
        images = {service: self.new['images']['runtime']['id'] for service in self.runtime_services}
        for service, image in [('web', 'web'), ('parser', 'parser'), ('word-parser', 'word-parser'),
                               ('audio-parser', 'audio'), ('website-fetcher', 'website-fetcher')]:
            images[service] = self.new['images'][image]['id']
        self.runtime_registry = registry
        self.runtime_overlay = deepcopy(overlay)
        self.runtime_descriptor_sha256 = bind_runtime_descriptor(
            self.work / 'images.json', registry, overlay, images, plan)
        self.runtime_switched = False
        self.runtime_prepared = False
        if hasattr(self, 'observation_packages'):
            self._bind_after_observation()

    def _bind_after_observation(self, *, normalize=False):
        """Bind expected metadata to the exact existing forward command files."""
        from community_docker_inventory import SCHEMA_V2, composition_record, descriptor_files
        from community_observation import private_bytes
        original = composition_record(execution_predecessor(self.work, self.private))
        if original['inventory'] != self.runtime_plan['before']:
            raise ValueError('Original forward composition differs from approved inventory')
        descriptor = self.work / 'images.json'
        raw = private_bytes(descriptor)
        if hashlib.sha256(raw).hexdigest() != self.runtime_descriptor_sha256:
            raise ValueError('Forward runtime descriptor changed')
        changes = json.loads(raw)['services']
        if not set(changes) <= set(original['services']):
            raise ValueError('Independent update cannot introduce a service')
        paths = [self.next[n + 1] for n, token in enumerate(self.next[:-1]) if token == '-f']
        admitted = {item['path']: item for item in original['descriptors']}
        if not paths or paths[-1] != str(descriptor) or any(p not in admitted for p in paths[:-1]):
            raise ValueError('Unadmitted forward descriptor path')
        # The existing command can retire an earlier image/package override,
        # never an override changing networks, ports, security or topology.
        allowed = {'image', 'volumes', 'environment', 'entrypoint', 'command', 'user', 'working_dir'}
        for path in set(admitted) - set(paths):
            # Clean setup only configures app, and must never be present on the operational app.
            # Other services can retain its historical Docker label after setup.
            setup_name = 'docker/production/compose.community-setup.yaml'
            if (original['schema'] == SCHEMA_V2 and self.runtime_plan['operation'] == 'extension-install'
                    and Path(path).name == 'compose.community-setup.yaml' and Path(path) == self.current / setup_name
                    and path not in original['active_descriptors']
                    and path not in original['service_descriptors']['app']):
                from community_compatibility import bounded, unique_fields
                from community_package_provenance import MANIFEST
                manifest = bounded(self.target / MANIFEST)
                if hashlib.sha256(manifest).hexdigest() != self.runtime_plan['before']['package_sha256']:
                    raise ValueError('Historical setup package differs')
                raw_setup = bounded(Path(path))
                subject = {'bytes': len(raw_setup), 'sha256': hashlib.sha256(raw_setup).hexdigest()}
                if (json.loads(manifest, object_pairs_hook=unique_fields)['subjects'][setup_name] != subject
                        or admitted[path]['sha256'] != subject['sha256']
                        or subject['sha256'] != '0d95c10bfa5b9bd8050a7948efcb8a8acbc983faa15be04b95f6ddc8e68ee021'):
                    raise ValueError('Unrecognized historical app-only setup descriptor')
                continue
            value = json.loads(private_bytes(Path(path)))
            if (type(value) is not dict or set(value) != {'services'}
                    or type(value['services']) is not dict or not set(value['services']) <= set(original['services'])
                    or any(type(v) is not dict or not set(v) <= allowed for v in value['services'].values())):
                raise ValueError('Retired descriptor requires separate transition acceptance')
            for service, entry in value['services'].items():
                if not set(entry.get('environment', {})) <= {
                        'AIBLUE_PACKAGE_REGISTRY', 'AIBLUE_PACKAGE_REGISTRY_SHA256', 'AIBLUE_RECOVERY_SEED_SHA256'}:
                    raise ValueError('Retired descriptor has installation configuration')
                for mount in entry.get('volumes', []):
                    if (type(mount) is not dict or mount.get('type') != 'bind' or mount.get('read_only') is not True
                            or mount.get('target') not in ('/opt/aiblue/official-packages',
                                '/opt/aiblue/official-packages.registry.json', '/opt/aiblue/recovery')):
                        raise ValueError('Retired descriptor has private data mounts')
                if set(entry) & {'entrypoint', 'command', 'user', 'working_dir'}:
                    if (entry.get('entrypoint') != ['/usr/local/bin/php', '/opt/aiblue/recovery/bootstrap.php']
                            or entry.get('command') not in ([], None) or entry.get('user') != '82:82'
                            or entry.get('working_dir') != '/var/www/html'):
                        raise ValueError('Retired descriptor has an unsupported runtime process')
        files = deepcopy(original['descriptors'])
        for path in paths:
            if path not in admitted:
                files.append({'path': path, 'sha256': self.runtime_descriptor_sha256})
            elif path == str(descriptor):
                files = [v for v in files if v['path'] != path]
                files.append({'path': path, 'sha256': self.runtime_descriptor_sha256})
        services = dict(original['services'])
        services.update({service: value['image'] for service, value in changes.items()})
        value = {**original, 'schema': SCHEMA_V2, 'inventory': deepcopy(self.runtime_plan['after']),
                 'services': services, 'descriptors': files, 'active_descriptors': paths,
                 'service_descriptors': {s: list(paths) if s in changes else descriptor_files(original, s).split(',')
                                         for s in services}}
        destination = self.work / 'after-observation.json'
        if destination.exists() or destination.is_symlink():
            if not normalize or hashlib.sha256(private_bytes(destination)).hexdigest() != getattr(self, 'after_observation_sha256', None):
                raise ValueError('Existing forward observation requires reconciliation')
        elif normalize:
            raise ValueError('Original forward observation was not bound')
        write(destination, value)
        self.after_observation, self.after_observation_sha256 = destination, hashlib.sha256(destination.read_bytes()).hexdigest()

    def verify_composition(self, plan):
        from community_runtime_composition import verify_runtime_mounts
        self.verify_target()
        if (self.runtime_plan != plan or
                hashlib.sha256((self.work / 'images.json').read_bytes()).hexdigest() != self.runtime_descriptor_sha256):
            raise ValueError('Runtime descriptor changed')
        if self.runtime_switched:
            services = self.runtime_services if self.runtime_prepared else ('app',)
            verify_runtime_mounts(self.call, self.next, self.runtime_root, self.runtime_registry, services)

    def installed_inventory(self):
        cores=json.loads(self.sql("SELECT coalesce(json_object_agg(package_id || '@' || version,digest),'{}') FROM ai_core_bindings"))
        has=self.sql("SELECT to_regclass('public.official_module_states') IS NOT NULL").strip()==b't'
        modules=json.loads(self.sql("SELECT coalesce(json_object_agg(id,version),'{}') FROM official_module_states")) if has else {}
        # Bind each installed module version to its signed runtime image, not a
        # guessed file path or an unverified semantic-version compatibility range.
        extensions={key:hashlib.sha256((key+'@'+version+'@'+self.old['images']['runtime']['id']).encode()).hexdigest() for key,version in modules.items()}
        return {'core_packages':cores,'extensions':extensions}

    def quiesce(self):
        self._quiesce(capture_configuration=True)

    def quiesce_recovery(self, plan):
        # Never issue a forward observation permit or overwrite the original
        # checkpoint caches from within a recovery. The native preflight must
        # already have authenticated the original checkpoint admission.
        from community_persistent_recovery import quiesce
        return quiesce(self, plan)

    def restore(self, plan):
        from community_persistent_recovery import restore
        return restore(self, plan)

    def recovery_health(self, plan):
        from community_persistent_recovery import health
        return health(self, plan)

    def reopen_recovery(self, plan):
        from community_persistent_recovery import reopen
        return reopen(self, plan)

    def failure_recovery(self, plan, phase):
        from community_persistent_recovery import close_ingress
        return close_ingress(self, plan, phase)

    def complete_recovery(self, plan, nonce):
        if plan != self.runtime_plan or nonce != self.recovery_nonce:
            raise ValueError('Exact recovered operation required')
        self.observation_permits.complete_recovery(self.recovery_authorization)

    def _quiesce(self, *, capture_configuration):
        if self.sql("SELECT count(*) FROM ai_runs WHERE state IN ('queued','running','cancelling')").strip() != b'0':
            raise ValueError('Active provider work must finish; no maintenance started')
        self.call(self.base+['exec','-T','app','php','artisan','down'])
        if self.sql("SELECT count(*) FROM ai_runs WHERE state IN ('queued','running','cancelling')").strip()!=b'0': raise ValueError('Active provider work must finish; nothing cancelled or retried')
        if capture_configuration and hasattr(self, 'runtime_plan'):
            # Stopping/recreating a worker destroys its private tmpfs. Capture
            # the exact per-container cache while every runtime is still alive.
            self.capture_configuration()
        ids=self.call(self.base+['ps','-q',*communityctl.WORKERS]).decode().split()
        # SIGTERM permits Laravel workers to finish. Never force-kill a paid job.
        if ids:
            self.call(['docker','kill','--signal','SIGTERM',*ids])
            for _ in range(60):
                rows=json.loads(self.call(['docker','inspect',*ids]))
                if all(not r['State']['Running'] for r in rows): break
                time.sleep(1)
            else: raise ValueError('Writers did not stop; no forced kill or migration')
        if self.sql("SELECT count(*) FROM ai_runs WHERE state IN ('queued','running','cancelling')").strip()!=b'0': raise ValueError('Work became active; no migration permitted')

    def backup_runtime(self):
        return communityctl.loaded_images(self.old_root, self.old)['runtime']

    def backup_objects(self):
        return self.base+['exec','-T','app','tar','-cf','-','-C','/var/www/html/storage','app/private','app/installer','framework']

    def capture_persistent_footprint(self, destination):
        from community_preservation import capture_subjects, file_digest, verify_archive_restore
        if not hasattr(self, 'preservation_captures'):
            raise ValueError('Ephemeral configuration was not captured before stopping writers')
        stopped = getattr(self, 'checkpoint_stopped_runtime', communityctl.WORKERS)
        admission = self.prepare_preservation(stopped=stopped)
        manifest, caches = self.preservation_captures
        if manifest != capture_subjects(admission, durable=True):
            raise ValueError('Private footprint changed after configuration capture')
        # The app must still be in maintenance. No raw configuration is read.
        probe = ('require "vendor/autoload.php";$a=require "bootstrap/app.php";'
                 '$a->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();'
                 'exit($a->isDownForMaintenance()?0:1);')
        if 'app' in stopped:
            self.verify_stopped_maintenance(admission)
        else:
            self.call(self.base + ['exec', '-T', 'app', 'php', '-r', probe])
        if self.sql("SELECT count(*) FROM ai_runs WHERE state IN ('queued','running','cancelling')").strip() != b'0':
            raise ValueError('Provider work fence lost before persistent capture')
        # Graceful Redis shutdown flushes its AOF and prevents rewrite races.
        # On failure, leave it stopped and ingress in maintenance for recovery.
        self.call(self.base + ['stop', '--timeout', '60', 'redis'])
        self.prepare_preservation(stopped=(*stopped, 'redis'))
        destination.mkdir(mode=0o700)
        verified = {}
        image = self.backup_runtime()
        for key, subject in manifest['subjects'].items():
            path = destination / (key + '.tar')
            if subject['identity']['type'] == 'tmpfs':
                source = self.work / 'configuration-checkpoint' / (key + '.tar')
                if file_digest(source) != caches[key]['archive_sha256']:
                    raise ValueError('Captured runtime configuration changed')
                shutil.copyfile(source, path)
                path.chmod(0o600)
            else:
                identity = subject['identity']
                # --mount is CSV syntax. This restricted transport never accepts
                # delimiter-bearing paths or follows a host bind symlink.
                if ',' in identity['source']:
                    raise ValueError('Unsupported private mount source encoding')
                if identity['type'] == 'bind' and Path(identity['source']).resolve() != Path(identity['source']):
                    raise ValueError('Private bind source changed or became a symlink')
                mount = 'type=' + identity['type'] + ',src=' + identity['source'] + ',dst=/checkpoint,readonly'
                helper = ['docker', 'run', '--rm', '--network', 'none', '--read-only', '--user', '0:0',
                          '--cap-drop', 'ALL', '--cap-add', 'DAC_READ_SEARCH', '--security-opt',
                          'no-new-privileges:true', '--mount', mount]
                kind = self.call(helper + ['--entrypoint', 'php', image, '-r',
                    '$s=lstat("/checkpoint");if(!$s||is_link("/checkpoint")){exit(1);}'
                    'echo is_dir("/checkpoint")?"directory":(is_file("/checkpoint")?"file":"invalid");'])
                if kind not in (b'directory', b'file'):
                    raise ValueError('Unsupported private checkpoint storage type')
                args = ['-C', '/checkpoint', '.'] if kind == b'directory' else ['-C', '/', 'checkpoint']
                self.capture_private_stream(helper + ['--entrypoint', 'tar', image, '-cf', '-', *args], path)
            verified[key] = verify_archive_restore(path, destination / (key + '.restored'))
        if set(verified) != set(manifest['subjects']):
            raise ValueError('Private checkpoint subject coverage is incomplete')
        # Receipt is private and encrypted with the data. Ownership restoration,
        # live inverse, installation identity and entitlement are separate gates.
        write(destination / 'manifest.json', {**manifest, 'captured': verified,
                                             'live_recovery_verified': False})
        self.call(self.base + ['start', 'redis'])
        if self.call(self.base + ['exec', '-T', 'redis', 'redis-cli', 'PING']).strip() != b'PONG':
            raise ValueError('Redis did not return privately ready after checkpoint')
        self.prepare_preservation(stopped=stopped)
        return hashlib.sha256((destination / 'manifest.json').read_bytes()).hexdigest()

    def backup(self):
        # Archive is private; key is retained separately. No secrets on argv/logs.
        key=self.work.parent/(self.work.name+'.backup-key')
        if key.is_symlink(): raise ValueError('Unsafe backup key')
        if not key.exists():
            fd=os.open(key,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
            with os.fdopen(fd,'wb') as f:f.write(secrets.token_bytes(32))
        runtime=self.backup_runtime()
        with tempfile.TemporaryDirectory(prefix='.backup-',dir=self.work) as tmp:
            root=Path(tmp)
            # Dump/object contents stream to files rather than unbounded RAM.
            def capture(args,path):
                with path.open('xb') as out:
                    r=subprocess.run(args,stdout=out,stderr=subprocess.DEVNULL,cwd=self.current)
                    if r.returncode: raise RuntimeError('Private backup stream failed')
            capture(self.base+['exec','-T','postgres','pg_dump','-U','platform_migrator','-Fc','aiblue_platform'],root/'database.dump')
            capture(self.backup_objects(),root/'objects.tar')
            shutil.copytree(self.private,root/'host-configuration',ignore=shutil.ignore_patterns('upgrade*'))
            members = ['database.dump','objects.tar','host-configuration']
            footprint = None
            if hasattr(self, 'runtime_plan'):
                footprint = self.capture_persistent_footprint(root / 'preservation')
                retained = root / 'host-configuration' / 'composition.json'
                shutil.copy2(execution_predecessor(self.work, self.private), retained)
                if hashlib.sha256(retained.read_bytes()).hexdigest() != self.preservation_admission.composition_sha256:
                    raise ValueError('Encrypted checkpoint predecessor differs from admitted composition')
                members.append('preservation')
            with tarfile.open(root/'payload.tar','w') as t:
                for name in members:t.add(root/name,arcname=name)
            archive=self.work/('backup-'+uuid.uuid4().hex+'.enc')
            crypto=['docker','run','--rm','--network','none','--user',str(os.getuid())+':'+str(os.getgid()),'--read-only','--cap-drop','ALL','-v',str(root)+':/backup','-v',str(key)+':/key:ro','--entrypoint','php',runtime,'scripts/backup-crypt.php']
            self.call(crypto+['encrypt','/key','/backup/payload.tar','/backup/encrypted'])
            captured_at = int(time.time())
            self.call(crypto+['decrypt','/key','/backup/encrypted','/backup/decrypted'])
            if package.legacy.digest(root/'payload.tar')!=package.legacy.digest(root/'decrypted'): raise ValueError('Backup decryption differs')
            # Restore to a unique unreferenced database; retain it as evidence.
            restored='aiblue_upgrade_restore_'+uuid.uuid4().hex
            self.sql('CREATE DATABASE '+restored,'postgres')
            with (root/'database.dump').open('rb') as inp:
                r=subprocess.run(self.base+['exec','-T','postgres','pg_restore','-U','platform_migrator','--exit-on-error','--no-owner','-d',restored],stdin=inp,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,cwd=self.current)
            if r.returncode: raise RuntimeError('Isolated restore failed; no migration')
            # Compare all user-table contents in deterministic row order.
            tables=self.sql("SELECT tablename FROM pg_tables WHERE schemaname='public' ORDER BY tablename").decode().splitlines()
            for table in tables:
                quoted='"'+table.replace('"','""')+'"'
                query='SELECT md5(coalesce(string_agg(r, E\'\\n\' ORDER BY r),\'\')) FROM (SELECT row_to_json(t)::text r FROM '+quoted+' t) s'
                if self.sql(query)!=self.sql(query,restored): raise ValueError('Restored rows differ')
            # Recover the object archive and actual files, without unsafe tar extraction.
            with tarfile.open(root/'decrypted') as t, (root/'recovered-objects.tar').open('xb') as out:
                shutil.copyfileobj(t.extractfile('objects.tar'),out)
            if package.legacy.digest(root/'recovered-objects.tar')!=package.legacy.digest(root/'objects.tar'): raise ValueError('Restored object archive differs')
            recovered=root/'recovered';recovered.mkdir()
            with tarfile.open(root/'recovered-objects.tar') as objects:
                for member in objects:
                    path=Path(member.name)
                    if path.is_absolute() or '..' in path.parts or not (member.isfile() or member.isdir()): raise ValueError('Unsafe private object; no migration')
                    dest=recovered/path
                    if member.isdir():dest.mkdir(parents=True,exist_ok=True)
                    else:
                        dest.parent.mkdir(parents=True,exist_ok=True)
                        with objects.extractfile(member) as inp, dest.open('xb') as out:shutil.copyfileobj(inp,out)
            # Private object bytes survive authenticated decryption and actual restore.

            shutil.copyfile(root/'encrypted',archive);archive.chmod(0o600)
            write(self.work/'backup-receipt.json',{'archive':archive.name,'sha256':package.legacy.digest(archive),'restored_database':restored,'table_count':len(tables),'configuration_preserved':True,
                                                'payload_sha256': package.legacy.digest(root/'payload.tar'),
                                                'backup_runtime_image': runtime,
                                                'preservation_manifest_sha256': footprint,
                                                'live_recovery_verified': False})
            # Publish only the two timestamps after the restored data and retained archive passed verification.
            write(self.private/'verified-backup-times.json', {'captured_at': captured_at, 'verified_at': int(time.time())})

    def load(self):
        self.verify_target()
        self.verify_release_compatibility(self.installed_inventory())
        self.call(['docker','image','load','-i',str(self.target/'pilot-images.tar.gz')])
        loaded = communityctl.loaded_images(self.target, self.new)
        services = {name: {'image': loaded['runtime']} for name in ['app', *communityctl.WORKERS]}
        for name, key in [('web', 'web'), ('parser', 'parser'), ('audio-parser', 'audio'),
                          ('word-parser', 'word-parser'), ('website-fetcher', 'website-fetcher')]:
            services[name] = {'image': loaded[key]}
        if hasattr(self, 'runtime_descriptor_sha256'):
            from community_runtime_composition import bind_runtime_descriptor
            self.runtime_descriptor_sha256 = bind_runtime_descriptor(
                self.work / 'images.json', self.runtime_registry, self.runtime_overlay,
                {name: value['image'] for name, value in services.items()}, self.runtime_plan,
                previous_digest=self.runtime_descriptor_sha256)
            if hasattr(self, 'observation_packages'):
                self._bind_after_observation(normalize=True)
        else:
            write(self.work / 'images.json', {'services': services})

    def migrate(self):
        self.verify_target()
        self.call(self.next+['-f',str(self.current/'docker/production/compose.community-setup.yaml'),'run','--rm','--no-deps','app','php','artisan','migrate','--database=migrator','--force'])

    def resume_migration(self):
        if not self.reconcile:raise ValueError('Review migration outcome explicitly; no automatic retry')
        probe='require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); $done=Illuminate\\Support\\Facades\\DB::connection("migrator")->table("migrations")->pluck("migration")->all(); foreach(glob("database/migrations/*.php") as $f){if(!in_array(basename($f,".php"),$done,true))exit(1);}'
        self.call(self.next+['-f',str(self.current/'docker/production/compose.community-setup.yaml'),'run','--rm','--no-deps','app','php','-r',probe])

    def switch(self):
        self.call(self.next+['up','-d','--no-deps','--force-recreate','app','web',*communityctl.PROCESSORS])
        cid=self.call(self.next+['ps','-q','app']).decode().strip()
        env=json.loads(self.call(['docker','inspect',cid,'--format','{{json .Config.Env}}']))
        if any(v.startswith('DB_MIGRATOR_PASSWORD=') for v in env):raise ValueError('Migration authority leaked; workers remain stopped')
        if hasattr(self, 'runtime_descriptor_sha256'):
            self.runtime_switched = True

    def inactive_extension_command(self):
        return self.next + ['-f', str(self.current / 'docker/production/compose.community-setup.yaml'),
                            'run', '--rm', '--no-deps', '-T', 'app', 'php']

    def register_inactive_extension(self, plan):
        from community_update_plan import require

        require(plan == self.runtime_plan and plan['operation'] == 'extension-install'
                and self.runtime_switched and not self.runtime_prepared,
                'Exact privately switched extension installation required')
        self.verify_composition(plan)
        additions = set(plan['after']['extensions']) - set(plan['before']['extensions'])
        require(len(additions) == 1, 'Exactly one inactive extension registration required')
        sku = additions.pop()
        require(plan['after']['extensions'][sku]['active'] is False
                and plan['before']['installation_id'] == plan['after']['installation_id'],
                'Independent registration cannot activate or change the installation')
        result = self.call(self.inactive_extension_command() + ['artisan', 'community:register-extension',
                           sku, plan['plan_sha256'], plan['before']['installation_id'], '--no-interaction'])
        require(result == b'independent_extension_registered\n', 'Inactive extension registration was not verified')

    def health(self):
        saved = json.loads((self.work / 'component-inventory.json').read_text())
        plan = getattr(self, 'runtime_plan', {})
        if plan.get('operation') == 'extension-install':
            sku = plan['eligibility']['sku']
            version = plan['after']['extensions'][sku]['version']
            image = self.new['images']['runtime']['id']
            saved['extensions'][sku] = hashlib.sha256((sku + '@' + version + '@' + image).encode()).hexdigest()
        if saved != self.installed_inventory(): raise ValueError('Installed component records changed during upgrade')
        self.call(self.next+['exec','-T','app','php','artisan','about','--only=environment'])
        # Laravel maintenance intentionally returns 503 until explicit reopen.
        self.call(self.next+['exec','-T','app','php','-r','require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); Illuminate\\Support\\Facades\\DB::select("select 1");'])

    def reopen(self):
        self.prepare_reopen()
        self.release_ingress()

    def prepare_reopen(self):
        self.prepare_workers(self.next)
        if hasattr(self, 'runtime_descriptor_sha256'):
            self.runtime_prepared = True

    def prepare_workers(self, command):
        self.call(command+['up','-d','--no-deps',*communityctl.WORKERS])
        self.require_fresh_worker_readiness(command)

    def require_fresh_worker_readiness(self, command):
        # Require a new heartbeat from the installed consumer while business
        # queues are paused. An earlier heartbeat cannot pass the reopening gate.
        bootstrap = 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); '
        heartbeat = (
            bootstrap + '$started=time(); '
            'Illuminate\\Support\\Facades\\Queue::later(1,new App\\Jobs\\WorkerHeartbeat(),"",App\\Jobs\\WorkerHeartbeat::QUEUE); '
            'echo $started;'
        )
        started = self.call(command+['exec','-T','app','php','-r',heartbeat]).decode().strip()
        if not started.isascii() or not started.isdigit():
            raise RuntimeError('Heartbeat could not be enqueued; maintenance remains enabled')
        probe = (
            bootstrap + '$s=$a->make(App\\Platform\\Operations\\Readiness::class); '
            'exit($s->workerHeartbeat()>(int)$argv[1] && $s->ready()?0:1);'
        )
        for _ in range(90):
            try:
                self.call(command+['exec','-T','app','php','-r',probe,started]);break
            except RuntimeError:time.sleep(1)
        else:raise RuntimeError('Readiness failed; maintenance remains enabled')

    def release_ingress(self):
        if hasattr(self, 'runtime_descriptor_sha256'):
            if not self.runtime_prepared:
                raise ValueError('Runtime workers are not privately ready')
            self.verify_composition(self.runtime_plan)
        self.call(self.next+['exec','-T','app','php','artisan','up'])
        self.call(self.next+['exec','-T','web','wget','-q','-O','/dev/null','http://127.0.0.1/ready'])
        marker = {'source_sha': self.new['source_sha'], 'previous_source': self.proof['from_source'],
                  'compose_override': str(self.work / 'images.json'),
                  'package': str(self.target), 'signature_record': str(self.record)}
        if hasattr(self, 'after_observation'):
            marker.update(schema='aiblue.community.current-release.v2', composition_record=str(self.after_observation))
        write(self.private/'current-release.json', marker)
