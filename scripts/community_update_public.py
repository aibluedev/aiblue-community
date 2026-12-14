"""Versioned read-only projection and frozen handoff on the existing agent.

Only host configuration selects artifacts. Browser requests carry identifiers,
never paths, inventories, rights, commands or authority. No new executor exists
here: admitted execution hands exactly one plan to apply_independent.
"""
from contextlib import contextmanager
from copy import deepcopy
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import select
import stat
import subprocess
import tempfile
import time
from uuid import UUID, uuid5

from community_compatibility import bounded as bounded_file, unique_fields, verify_record
from community_docker_inventory import capture_clean_composition, composition_record, observation_compose
from community_upgrade_docker import SCOPED_FIRST_DELIVERY, scoped_first_delivery
from community_independent_upgrade import (SignedCommunityEdge, SignedExtension, SignedPlatformBaseline,
                                           authenticated_packages, apply_independent)
from community_observation import (EXTENSION_OPERATIONS, INDEPENDENT_EXTENSION, INDEPENDENT_PLATFORM,
                                   ObservationPermits,
                                   digest, new_execution_workspace, private_bytes, record)
from community_platform_observation import BASELINE, authenticated_baseline, authenticated_platform, observe_composition
from community_runtime_composition import read_application_state
from community_extension_payload import sha as stream_subject
from community_update_plan import (INVENTORY, PLAN, PLATFORM, extension_plan, extension_selection_plan, fields, inventory,
                                   platform, require, verify_community_plan, matches, SKU, VERSION)
from community_upgrade import write

SCHEMA = 'aiblue.updates.public.v1'
LIMIT = 262144
HEX = re.compile(r'[a-f0-9]{64}\Z')
OPERATION = re.compile(r'[a-f0-9]{32}\Z')
PHASES = frozenset(('preflight', 'quiesce', 'backup', 'load', 'migrate', 'switch', 'health', 'reopen',
                    'restore', 'recovery_health', 'verify_recovery', 'reopen_recovery'))
REASONS = frozenset(('coordinator_unavailable', 'not_configured', 'artifact_v2_unavailable',
    'observation_unavailable', 'observation_expired', 'observation_revoked', 'projection_too_large',
    'incompatible_selection', 'selection_stale', 'preview_unavailable', 'native_execution_unqualified',
    'entitlement_authority_unavailable', 'runtime_registration_attestation_unavailable',
    'source_untrusted', 'operation_in_progress'))


class Unavailable(ValueError):
    def __init__(self, reason):
        if reason not in REASONS: raise ValueError('Invalid public failure code')
        self.reason = reason
        super().__init__(reason)


def unavailable(reason):
    if reason not in REASONS: raise ValueError('Invalid public failure code')
    return {'schema': SCHEMA, 'state': 'unavailable', 'reason': reason, 'observation': None,
            'releases': [], 'preview': None, 'history': [],
            'capabilities': {'preview': False, 'freeze': False, 'apply': False, 'bulk_apply': False}}


def command(agent, args, data=None):
    require(data is None or (isinstance(data, bytes) and len(data) <= 8192), 'Bounded fixed observation input required')
    process = subprocess.Popen(args, stdin=subprocess.PIPE if data is not None else subprocess.DEVNULL,
                               stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, cwd=agent.root)
    output, deadline = bytearray(), time.monotonic() + 30
    try:
        if data is not None:
            process.stdin.write(data)
            process.stdin.close()
        while True:
            remaining = deadline - time.monotonic()
            if remaining <= 0 or not select.select([process.stdout], [], [], remaining)[0]:
                raise Unavailable('observation_unavailable')
            block = os.read(process.stdout.fileno(), min(65536, LIMIT + 1 - len(output)))
            if not block: break
            output.extend(block)
            if len(output) > LIMIT: raise Unavailable('projection_too_large')
        if process.wait(timeout=max(0.1, deadline - time.monotonic())):
            raise Unavailable('observation_unavailable')
        return bytes(output)
    finally:
        if process.stdin is not None and not process.stdin.closed:
            try: process.stdin.close()
            except OSError: pass
        process.stdout.close()
        if process.poll() is None:
            # This is only the read-only observer CLI, never a writer/provider.
            process.terminate()
            try: process.wait(timeout=2)
            except subprocess.TimeoutExpired: process.kill(); process.wait()


class Inputs:
    """References from the owner's existing private agent configuration only."""
    def __init__(self, agent, *, recovery_workspace=None):
        self.agent = agent
        configured = agent.config.get('independent_inputs')
        if not isinstance(configured, str): raise Unavailable('not_configured')
        recovering = recovery_workspace is not None
        self.path = recovery_workspace / 'approved-host-inputs.json' if recovering else Path(configured)
        require(self.path.is_absolute() and self.path.resolve() == self.path, 'Canonical host input custody required')
        self.raw = private_bytes(self.path)
        data = json.loads(self.raw, object_pairs_hook=unique_fields)
        common = {'schema', 'channel_sha256', 'installed', 'target', 'packages'}
        require(type(data) is dict and (
            (set(data) == common | {'edge'} and data['schema'] == 'aiblue.updates.host-inputs.v1')
            or (set(data) == common | {'baseline'} and data['schema'] == 'aiblue.updates.host-inputs.v2'
                and data['target'] is None and (recovering or agent.candidate is None))
        ) and (recovering or data['channel_sha256'] == (agent.candidate['id'] if agent.candidate else None)),
                'Candidate custody differs')
        self.data = data
        for side in ('installed', 'target'):
            value = data[side]
            if side == 'target' and value is None: continue
            require(type(value) is dict and set(value) == {'root', 'record'}, 'Exact package custody required')
            for key in ('root', 'record'):
                p = Path(value[key]); require(p.is_absolute() and p.resolve() == p and p.is_dir(), 'Canonical package custody required')
        baseline_only = 'baseline' in data
        reference = data['baseline' if baseline_only else 'edge']
        require(type(reference) is dict and set(reference) == {'record', 'signature', 'public_key'},
                'Exact signed platform binding custody required')
        custody = tuple(Path(reference[k]) for k in ('record', 'signature', 'public_key'))
        self.baseline = SignedPlatformBaseline(*custody) if baseline_only else None
        self.edge = None if baseline_only else SignedCommunityEdge(*custody)
        self.statement, signed_sha256 = verify_record(*custody, agent.fingerprint)
        self.edge_sha256 = None if baseline_only else signed_sha256
        if self.statement.get('schema') != (BASELINE if baseline_only else 'aiblue.community.compatibility.v2'):
            raise Unavailable('artifact_v2_unavailable')
        self.extensions = {}
        self.install_observations = {}
        self.first_delivery_records = {}
        observation_pins = {}
        require(type(data['packages']) is list and len(data['packages']) <= 512, 'Bounded authenticated package set required')
        for item in data['packages']:
            package_fields = {'sku', 'manifest_sha256', 'record', 'signature', 'public_key', 'archive'}
            require(type(item) is dict and package_fields <= set(item)
                    and set(item) <= package_fields | {'install_observation', 'first_delivery_authorization'},
                    'Exact extension custody required')
            key = (item['sku'], item['manifest_sha256'])
            require(key not in self.extensions, 'Duplicate package custody')
            self.extensions[key] = SignedExtension(*(Path(item[k]) for k in ('record', 'signature', 'public_key', 'archive')))
            if 'first_delivery_authorization' in item:
                authorization = item['first_delivery_authorization']
                fields(authorization, {'record', 'sha256'}, 'Exact first-delivery custody required')
                require(agent.edition == 'community' and baseline_only and (item['sku'] == 'official.billing' or item['sku'] in SCOPED_FIRST_DELIVERY)
                        and 'install_observation' in item and matches(authorization['sha256'], HEX)
                        and isinstance(authorization['record'], str)
                        and Path(authorization['record']).is_absolute(), 'Unsupported first-delivery custody')
                # The protected catalog already binds the path and digest. Recovery
                # can authenticate the inverse without reopening the forward receipt.
                self.first_delivery_records[item['manifest_sha256']] = authorization
            if 'install_observation' in item:
                reference = item['install_observation']
                fields(reference, {'record', 'signature', 'public_key'}, 'Exact staged observation custody required')
                paths = tuple(Path(reference[k]) for k in ('record', 'signature', 'public_key'))
                require(all(path.is_absolute() and path.resolve() == path for path in paths),
                        'Canonical staged observation paths required')
                pins = {str(path): hashlib.sha256(bounded_file(path)).hexdigest() for path in paths}
                observation, signature_subject = verify_record(*paths, agent.fingerprint)
                require(pins[str(paths[0])] == signature_subject, 'Staged observation changed during verification')
                fields(observation, {'schema', 'edition', 'sku', 'manifest_sha256', 'before_inventory_sha256', 'after'},
                       'Exact staged extension observation required')
                require(observation['schema'] == 'aiblue.extension-install-observation.v1'
                        and observation['edition'] == agent.edition and observation['sku'] == item['sku']
                        and observation['manifest_sha256'] == item['manifest_sha256']
                        and matches(observation['before_inventory_sha256'], HEX),
                        'Staged observation does not bind this package')
                inventory(observation['after'])
                self.install_observations[item['manifest_sha256']] = observation
                require(all(path not in observation_pins or observation_pins[path] == sha
                            for path, sha in pins.items()), 'Staged observation custody changed')
                observation_pins.update(pins)
        signers = agent.config.get('extension_signers', {})
        require(type(signers) is dict, 'Host-configured extension signers required')
        self.signers = signers
        self.manifests, self.packages = authenticated_packages(self.extensions, signers)
        for sha in self.first_delivery_records:
            value = self.manifests[sha]
            require(value['sku'] not in SCOPED_FIRST_DELIVERY or value['version'] == SCOPED_FIRST_DELIVERY[value['sku']][0],
                    'Only CASTIA 0.1.0 manual first delivery is admitted')
        for value in self.manifests.values():
            require(matches(value['sku'], SKU) and matches(value['version'], VERSION)
                    and type(value['published_at']) is int and value['published_at'] > 0
                    and matches(value['payload_sha256'], HEX) and value['platform'] == 'linux/amd64',
                    'Invalid authenticated public release fields')
        self.pins = observation_pins
        for value in (*custody,
                      *(p for source in self.extensions.values() for p in (source.record, source.signature, source.public_key))):
            sha = hashlib.sha256(bounded_file(value)).hexdigest()
            require(self.pins.setdefault(str(value), sha) == sha, 'Signed metadata changed during input verification')
        for package in self.packages.values():
            require(package.archive.resolve() == package.archive and package.archive.is_file()
                    and not package.archive.is_symlink(), 'Exact retained payload artifact required')
            with package.archive.open('rb') as stream:
                require(stream_subject(stream) == package.payload, 'Retained payload differs from signed manifest')
        if self.baseline is not None:
            self.read_platform = self._baseline_platform
        else:
            self.read_platform = self._full_platform if agent.edition == 'full' else self._community_platform
        self.installed = self.read_platform('installed')
        self.target = self.read_platform('target') if data['target'] is not None else None
        require(self.installed.state['source_sha'] == agent.installed()
                and (recovering or not agent.candidate or (self.target is not None
                     and self.target.state['source_sha'] == agent.candidate['to_source'])), 'Observed release source differs')
        self.check_unchanged()
        self.identity = digest({'catalog_sha256': hashlib.sha256(self.raw).hexdigest(), 'pins': self.pins,
                                'installed': self.installed.state, 'target': self.target.state if self.target else None})

    def _baseline_platform(self, side):
        require(side == 'installed' and self.baseline is not None,
                'A signed baseline can observe only the installed package')
        value = self.data[side]
        return authenticated_baseline(Path(value['root']), Path(value['record']), self.baseline.record,
                                      self.baseline.signature, self.baseline.public_key, self.agent.fingerprint,
                                      edition=self.agent.edition)

    def _community_platform(self, side):
        value = self.data[side]
        return authenticated_platform(Path(value['root']), Path(value['record']), self.edge.record,
                                      self.edge.signature, self.edge.public_key, self.agent.fingerprint)

    def _full_platform(self, side):
        from full_independent_update import authenticated_full_platform
        value = self.data[side]
        return authenticated_full_platform(Path(value['root']), Path(value['record']), self.statement,
                                            self.edge_sha256, self.agent.fingerprint)

    def check_unchanged(self):
        require(private_bytes(self.path) == self.raw, 'Host input custody changed')
        require(all(hashlib.sha256(bounded_file(Path(path))).hexdigest() == sha for path, sha in self.pins.items()),
                'Authenticated artifact metadata changed')

    def first_delivery_approval(self, manifest_sha256):
        reference = self.first_delivery_records.get(manifest_sha256)
        require(reference is not None, 'First-delivery authorization unavailable')
        path = Path(reference['record'])
        require(path.resolve() == path, 'Canonical first-delivery custody required')
        raw = private_bytes(path)
        require(len(raw) <= 65536 and hashlib.sha256(raw).hexdigest() == reference['sha256'],
                'First-delivery custody changed')
        return raw

    def selected_packages(self, state):
        result = {}
        for sku, item in state['extensions'].items():
            package = self.packages[item['manifest_sha256']]
            manifest = self.manifests[item['manifest_sha256']]
            require(manifest['sku'] == sku and manifest['version'] == item['version']
                    and manifest['payload_sha256'] == item['payload_sha256'], 'Installed package projection differs')
            result[sku] = package
        return result

    def releases(self):
        result = []
        if self.target is not None:
            result.append({'id': self.target.state['package_sha256'], 'kind': 'platform', 'sku': None,
                'version': self.agent.candidate['version'] if self.agent.candidate else None,
                'source_sha': self.target.state['source_sha'], 'manifest_sha256': self.target.state['package_sha256'],
                'published_at': None, 'notes': None})
        for sha, item in sorted(self.manifests.items()):
            result.append({'id': sha, 'kind': 'extension', 'sku': item['sku'], 'version': item['version'],
                           'source_sha': None, 'manifest_sha256': sha, 'published_at': item['published_at'], 'notes': None})
        return result


class PublicUpdates:
    def __init__(self, agent):
        self.agent = agent
        self.private = agent.root / ('private' if agent.edition == 'full' else '.aiblue-install')
        self.permits = ObservationPermits(agent.root, agent.state, edition=agent.edition)
        self.observed_file = agent.state / 'independent-observation.json'
        self.preview_file = agent.state / 'independent-preview.json'

    def clean_community_expectation(self, inputs, context, call):
        from community_package_provenance import MANIFEST
        from communityctl import PROCESSORS, compose

        root = self.agent.root
        bootstrap = record(self.private / 'bootstrap.json')
        sealed = record(self.private / 'operational.json')
        installation, configuration = self.permits.identity()
        require(sealed == {'project': bootstrap['project'], 'configuration_sha256': configuration}
                and bootstrap['source_sha'] == inputs.installed.state['source_sha']
                and installation == context['installation_id'], 'Clean installation seal differs')
        require(private_bytes(root / '.env') == private_bytes(self.private / 'compose.env'),
                'Clean Compose environment differs')
        base = compose(root, active=False)
        main = 'docker/production/compose.community.yaml'
        setup = 'docker/production/compose.community-setup.yaml'
        retained = Path(inputs.data['installed']['root'])
        raw = bounded_file(retained / MANIFEST)
        require(hashlib.sha256(raw).hexdigest() == inputs.installed.state['package_sha256'],
                'Retained clean manifest differs')
        manifest = json.loads(raw, object_pairs_hook=unique_fields)
        paths = {}
        for name in (main, setup):
            path = root / name
            raw = bounded_file(path)
            subject = {'bytes': len(raw), 'sha256': hashlib.sha256(raw).hexdigest()}
            require(path.resolve() == path and subject == manifest['subjects'][name], 'Clean signed descriptor differs')
            paths[str(path)] = subject['sha256']
        active = [str(root / main)]
        bridge = self.private / 'updates-compose.json'
        if bridge.exists() or bridge.is_symlink():
            raw = private_bytes(bridge)
            expected_bridge = {'services': {'app': {'environment': {
                'AIBLUE_UPDATES_SOCKET': '/run/aiblue-updates/agent.sock',
                'AIBLUE_UPDATES_KEY_FILE': '/run/aiblue-updates/bridge.key',
            }, 'volumes': [{'type': 'bind', 'source': str(Path(self.agent.config['socket']).parent),
                            'target': '/run/aiblue-updates', 'read_only': True}]}}}
            require(json.loads(raw, object_pairs_hook=unique_fields) == expected_bridge, 'Clean update bridge differs')
            active.append(str(bridge))
            paths[str(bridge)] = hashlib.sha256(raw).hexdigest()
        require(base == ['docker', 'compose', '--env-file', str(root / '.env'), '-p', bootstrap['project']]
                + [part for path in active for part in ('-f', path)], 'Clean Compose environment or descriptors differ')
        workers = tuple(self.agent.runtime_workers())
        infrastructure = ('edge', 'postgres', 'redis')
        services = ('app', 'web', *workers, *PROCESSORS, *infrastructure)
        chains = {name: [active, active[:1]] for name in services}
        for name in ('edge', 'web', *PROCESSORS):
            chains[name] += [active + [str(root / setup)], active[:1] + [str(root / setup)]]
        state = {'schema': INVENTORY, **inputs.installed.state, 'installation_id': installation,
                 'core_packages': {}, 'extensions': {}}
        composition = capture_clean_composition(base, services, chains, paths, state, call)
        rendered = json.loads(call(base + ['config', '--format', 'json']), object_pairs_hook=unique_fields)
        rendered_services = rendered['services']
        require(isinstance(rendered_services, dict), 'Clean Compose service inventory is invalid')
        for name in infrastructure:
            service = rendered_services.get(name)
            image = service.get('image') if isinstance(service, dict) else None
            require(isinstance(image, str) and re.fullmatch(r'[a-z0-9:/_.-]+@sha256:[a-f0-9]{64}', image),
                    'Clean infrastructure image is not pinned')
            image_id = call(['docker', 'image', 'inspect', '--format', '{{.Id}}', image]).decode().strip()
            require(composition['services'][name] == image_id, 'Clean infrastructure image differs')
        return composition

    @contextmanager
    def composition_for_check(self, path, inputs, context, call):
        if path.exists() or path.is_symlink():
            yield path, None
            return
        require(self.agent.edition == 'community' and self.agent.candidate is None
                and inputs.baseline is not None and path == self.private / 'composition.json',
                'An exact protected composition is required')
        lock_path = self.private / 'upgrade.lock'
        with os.fdopen(os.open(lock_path, os.O_WRONLY | os.O_CREAT | os.O_NOFOLLOW, 0o600), 'a') as lock:
            info = os.fstat(lock.fileno())
            require(stat.S_ISREG(info.st_mode) and info.st_uid == os.geteuid() and not info.st_mode & 0o077,
                    'Owner-only host upgrade lock required')
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            if path.exists() or path.is_symlink():
                yield path, None
                return
            changed = (self.private / 'current-release.json', self.private / 'upgrade.json')
            require(not any(item.exists() or item.is_symlink() for item in changed),
                    'Previously updated installation requires its retained composition')
            composition = self.clean_community_expectation(inputs, context, call)
            with tempfile.TemporaryDirectory(prefix='initial-composition-', dir=self.agent.state) as temporary:
                expectation = Path(temporary) / 'expectation.json'
                write(expectation, composition)
                yield expectation, path

    def observe(self):
        inputs = Inputs(self.agent)
        if self.agent.candidate is None:
            self.permits.bind_installed_check(inputs.installed)
        if os.environ.get('DOCKER_HOST') or os.environ.get('DOCKER_CONTEXT'):
            raise Unavailable('coordinator_unavailable')
        endpoint = command(self.agent, ['docker', 'context', 'inspect', '--format', '{{.Endpoints.docker.Host}}']).strip()
        require(endpoint.startswith(b'unix://'), 'Intended local Docker observer required')
        context = self.permits.context('check')
        composition_path = self.active_composition_path()
        call = lambda args, data=None: command(self.agent, args, data)
        with self.composition_for_check(composition_path, inputs, context, call) as (path, initial):
            composition = composition_record(path)
            environment = private_bytes(self.private / 'compose.env')
            result, capability = self.observe_bound_composition(path, inputs, context, call)
            require(composition_record(path) == composition and self.active_composition_path() == composition_path
                    and private_bytes(self.private / 'compose.env') == environment,
                    'Active composition or Compose environment changed during Check')
            composition = {**composition, 'inventory': result}
            if initial is not None:
                require(not initial.exists() and not initial.is_symlink(), 'Initial composition already recorded')
                write(initial, composition)
        observed_at = int(time.time())
        body = {'context': context, 'inventory': result, 'inputs_sha256': inputs.identity,
                'observed_at': observed_at, 'releases': inputs.releases(),
                'predecessor_binding': self.predecessor_binding(composition, environment)}
        body['sha256'] = digest(body)
        body['capability'] = capability  # Private host custody, never projected.
        write(self.observed_file, body)
        return body, inputs

    def active_composition_path(self):
        marker_path = self.private / 'current-release.json'
        marker = record(marker_path) if marker_path.exists() or marker_path.is_symlink() else {}
        path = Path(marker['composition_record']) if 'composition_record' in marker else self.private / 'composition.json'
        require(path.is_absolute() and path.resolve() == path, 'Canonical installed composition custody required')
        return path

    @staticmethod
    def predecessor_binding(composition, environment):
        # Canonical bytes match community_upgrade.write and the backup profile.
        return {'composition_sha256': hashlib.sha256(json.dumps(composition, sort_keys=True).encode()).hexdigest(),
                'compose_environment_sha256': hashlib.sha256(environment).hexdigest()}

    def stage_predecessor(self, body, workspace):
        observed, _ = self.current()
        require(observed['sha256'] == body['observation_sha256'] and observed['inventory'] == body['plan']['before'],
                'Frozen plan differs from the admitted predecessor')
        path = self.active_composition_path()
        composition = {**composition_record(path), 'inventory': observed['inventory']}
        environment = private_bytes(self.private / 'compose.env')
        binding = self.predecessor_binding(composition, environment)
        require(self.active_composition_path() == path and binding == observed['predecessor_binding'],
                'Active composition differs from the admitted predecessor')
        write(workspace / 'predecessor-composition.json', composition)
        write(workspace / 'predecessor-binding.json', binding)

    def observe_bound_composition(self, composition_path, inputs, context, call):
        composition = composition_record(composition_path)
        require(composition['inventory']['installation_id'] == context['installation_id']
                and platform(composition['inventory']) == inputs.installed.state, 'Installed host custody differs')
        packages = inputs.selected_packages(composition['inventory'])
        environment = self.private / 'compose.env'
        base = observation_compose(composition, environment)
        image_verifier = None
        if self.agent.edition == 'full':
            from full_independent_update import admit_full_observation, verify_full_images
            admit_full_observation(self.agent, inputs, composition, base)
            image_verifier = verify_full_images
        permit = self.permits.issue('check')
        result = observe_composition(composition_path, Path(inputs.data['installed']['root']),
                lambda: inputs.read_platform('installed'), packages, call,
                lambda: read_application_state(call, base, permit, credential_path=self.private / 'pg-installed-state-password'),
                project=composition['project'],
                runtime_services=tuple(['app', *self.agent.runtime_workers()]), check=True,
                image_verifier=image_verifier, env_file=environment)
        self.permits.validate(permit['capability'])
        require(self.permits.context('check') == context, 'Observation epoch changed')
        inputs.check_unchanged()
        return result, permit['capability']

    def current(self, *, fresh=False):
        if fresh: return self.observe()
        value = record(self.observed_file)
        if int(time.time()) - value['observed_at'] > 300 or value['observed_at'] > int(time.time()):
            raise Unavailable('observation_expired')
        try:
            self.permits.validate(value['capability'])
            require(self.permits.context('check') == value['context'], 'Observation context changed')
        except (ValueError, OSError, KeyError): raise Unavailable('observation_revoked') from None
        inventory(value['inventory'])
        unsigned = {k: v for k, v in value.items() if k not in ('sha256', 'capability')}
        require(digest(unsigned) == value['sha256'], 'Protected observation changed')
        return value, None

    def derive(self, value, inputs, selection):
        require(type(selection) is list and 1 <= len(selection) <= 32
                and all(isinstance(v, str) and HEX.fullmatch(v) for v in selection)
                and len(set(selection)) == len(selection), 'Exact bounded release selection required')
        before = value['inventory']
        inventory(before)
        if inputs.target is not None and selection == [inputs.target.state['package_sha256']]:
            return verify_community_plan(inputs.edge.record, inputs.edge.signature, inputs.edge.public_key,
                                          self.agent.fingerprint, before, inputs.target.state, inputs.manifests)
        require(inputs.target is None or inputs.target.state['package_sha256'] not in selection,
                'Mixed platform/extension selection is not admitted')
        new = [sha for sha in selection if inputs.manifests[sha]['sku'] not in before['extensions']]
        if new:
            require(len(selection) == 1, 'An initial extension installation requires a single package')
            sha = new[0]
            staged = inputs.install_observations.get(sha)
            require(staged is not None and digest(before) == staged['before_inventory_sha256'],
                    'Staged installation observation is missing or belongs to a different predecessor')
            sku = inputs.manifests[sha]['sku']
            after = staged['after']
            require(after['extensions'].get(sku, {}).get('manifest_sha256') == sha,
                    'Staged installation observation has a different package')
            return extension_plan('extension-install', sku, before, after, inputs.manifests)
        after = deepcopy(before)
        skus = []
        for sha in selection:
            manifest = inputs.manifests[sha]
            sku = manifest['sku']
            require(sku in before['extensions'] and sku not in skus, 'Exact installed extension successor required')
            old = before['extensions'][sku]
            after['extensions'][sku] = {**old, 'version': manifest['version'], 'manifest_sha256': sha,
                'payload_sha256': manifest['payload_sha256'],
                'revision': str(uuid5(UUID(before['installation_id']), old['revision'] + ':' + sha))}
            skus.append(sku)
        if len(skus) == 1: return extension_plan('extension-update', skus[0], before, after, inputs.manifests)
        return extension_selection_plan(skus, before, after, inputs.manifests)

    def preview(self, actor, observation_sha256, selection):
        require(type(actor) is int and actor > 0, 'Exact operator actor required')
        value, _ = self.current()
        if value['sha256'] != observation_sha256: raise Unavailable('selection_stale')
        inputs = Inputs(self.agent)
        if inputs.identity != value['inputs_sha256']: raise Unavailable('selection_stale')
        try: plan = self.derive(value, inputs, selection)
        except (ValueError, KeyError): raise Unavailable('incompatible_selection') from None
        inputs.check_unchanged()
        self.permits.validate(value['capability'])
        require(self.permits.context('check') == value['context'], 'Preview observation epoch changed')
        bound = {'actor': actor, 'installation_id': value['inventory']['installation_id'],
                 'observation_sha256': value['sha256'], 'selection': sorted(selection), 'plan': plan,
                 'inputs_sha256': inputs.identity, 'context': value['context']}
        body = {**bound, 'sha256': digest(bound), 'state': 'preview'}
        write(self.preview_file, body)
        return self.public_preview(body)

    def frozen(self, actor, preview_sha256, *, freeze=False):
        body = record(self.preview_file)
        require(type(actor) is int and actor > 0 and body['actor'] == actor
                and body['sha256'] == preview_sha256, 'Preview actor or identifier differs')
        bound = {k: v for k, v in body.items() if k not in ('sha256', 'state')}
        require(digest(bound) == preview_sha256, 'Frozen preview changed')
        old, _ = self.current()
        if old['sha256'] != body['observation_sha256']: raise Unavailable('selection_stale')
        # A fresh authorized runtime snapshot, not TTL alone, rejects changed
        # activation/config/rights/installation before freezing or executing.
        fresh, inputs = self.current(fresh=True)
        require(fresh['context'] == body['context'] and fresh['inventory'] == body['plan']['before']
                and 'predecessor_binding' in old and fresh['predecessor_binding'] == old['predecessor_binding']
                and inputs.identity == body['inputs_sha256']
                and self.derive(fresh, inputs, body['selection']) == body['plan'], 'Frozen plan inputs drifted')
        # Preserve the old epoch ID for the frozen admission. The fresh receipt
        # is separate; carry its actual capability/time without inventing state.
        refreshed = {**old, 'capability': fresh['capability']}
        write(self.observed_file, refreshed)
        if freeze:
            if self.is_scoped_first_delivery(body['plan']):
                self.verify_scoped_delivery(body, inputs)
            elif self.is_billing_first_delivery(body['plan']):
                self.verify_billing_delivery(body, inputs)
            body['state'] = 'frozen'
            write(self.preview_file, body)
            folder = self.agent.state / 'frozen-plans'
            folder.mkdir(mode=0o700, exist_ok=True)
            info = folder.lstat()
            require(folder.resolve() == folder and stat.S_ISDIR(info.st_mode) and info.st_uid == os.geteuid()
                    and not info.st_mode & 0o077, 'Protected frozen-plan custody required')
            destination = folder / (preview_sha256 + '.json')
            if destination.exists(): require(record(destination) == body, 'Frozen plan conflict')
            else: write(destination, body)
        require(body['state'] == 'frozen', 'A frozen plan is required')
        return body, inputs

    @staticmethod
    def public_preview(body):
        fields(body, {'actor', 'installation_id', 'observation_sha256', 'selection', 'plan',
                      'inputs_sha256', 'context', 'sha256', 'state'}, 'Exact protected preview required')
        plan = body['plan']
        fields(plan, {'schema', 'operation', 'before', 'after', 'recovery', 'eligibility', 'edge_sha256', 'plan_sha256'},
               'Exact canonical preview plan required')
        inventory(plan['before']); inventory(plan['after'])
        require(plan['schema'] == PLAN and plan['operation'] in (EXTENSION_OPERATIONS | {'community-update'})
                and digest({k: v for k, v in plan.items() if k != 'plan_sha256'}) == plan['plan_sha256']
                and digest({k: v for k, v in body.items() if k not in ('sha256', 'state')}) == body['sha256']
                and body['state'] in ('preview', 'frozen') and matches(body['observation_sha256'], HEX)
                and type(body['selection']) is list and 1 <= len(body['selection']) <= 32
                and all(matches(item, HEX) for item in body['selection'])
                and len(set(body['selection'])) == len(body['selection']), 'Preview public projection differs')
        return {'sha256': body['sha256'], 'plan_sha256': plan['plan_sha256'],
                'observation_sha256': body['observation_sha256'], 'selection': body['selection'],
                'operation': plan['operation'], 'before': plan['before'], 'after': plan['after'],
                'state': body['state'], 'execution': 'not_started'}

    def history(self):
        paths = [self.private / 'upgrade.json', *sorted(self.private.glob('upgrade-*.json'))[-19:]]
        result = []
        for path in paths:
            if not path.exists() or (path.name != 'upgrade.json' and not re.fullmatch(r'upgrade-[a-f0-9]{64}\.json', path.name)): continue
            try:
                value = record(path)
                recovery = value.get('recovery')
                state = recovery if type(recovery) is dict else value
                phase = state.get('inflight')
                if phase not in PHASES: phase = None
                identity = value.get('identity')
                if not isinstance(identity, dict): continue
                plan = identity.get('plan_sha256')
                current = path.name == 'upgrade.json'
                job_state = self.agent.job.get('state') if current else None
                worker = getattr(self.agent, 'worker', None)
                running = job_state == 'applying' and worker is not None and worker.is_alive()
                result.append({'operation_id': None, 'plan_sha256': plan if isinstance(plan, str) and HEX.fullmatch(plan) else None,
                    'state': 'recovered' if value.get('recovered') else ('reconciliation_required' if state.get('failure')
                    else ('completed' if value.get('completed') else ('in_progress' if running
                    else 'interrupted' if job_state == 'interrupted' else 'reconciliation_required'))),
                    'phase': phase, 'kind': 'recovery' if recovery else 'forward', 'occurred_at': None})
            except (OSError, ValueError, KeyError, TypeError): continue
        return result[:20]

    def unused_frozen_preview(self, body, value):
        preview = self.public_preview(body)
        if (self.agent.edition != 'community' or preview['state'] != 'frozen'
                or preview['observation_sha256'] != value['sha256']
                or body['plan']['before'] != value['inventory']
                or self.agent.job.get('state') in ('applying', 'downloading', 'interrupted')):
            return False
        state = self.agent.state
        if record(state / 'frozen-plans' / (preview['sha256'] + '.json')) != body:
            return False
        uses = state / 'frozen-plan-uses.json'
        return not (uses.exists() or uses.is_symlink()) or preview['sha256'] not in record(uses)

    def admitted_platform_preview(self, body, value):
        from community_preservation import authenticate_platform_admission
        from provenance import Failure

        try:
            if not self.unused_frozen_preview(body, value):
                return False
            authenticate_platform_admission(self.permits, body['plan'], self.active_composition_path(),
                                            self.agent.public_key, self.agent.fingerprint)
            return True
        except (OSError, ValueError, KeyError, TypeError, Failure):
            return False

    @staticmethod
    def is_billing_first_delivery(plan):
        eligibility = plan.get('eligibility')
        return (plan['operation'] == 'extension-install' and type(eligibility) is dict
                and eligibility.get('sku') == 'official.billing')

    @staticmethod
    def is_scoped_first_delivery(plan):
        return scoped_first_delivery(plan) is not None

    def verify_scoped_delivery(self, body, inputs):
        from community_upgrade_docker import verify_scoped_first_delivery

        plan = body['plan']
        require(self.agent.edition == 'community' and self.is_scoped_first_delivery(plan)
                and inputs.baseline is not None and inputs.identity == body['inputs_sha256'],
                'Exact frozen scoped extension delivery required')
        entry = plan['after']['extensions'][scoped_first_delivery(plan)]
        approval = inputs.first_delivery_approval(entry['manifest_sha256'])
        composition = composition_record(self.active_composition_path())
        compose = observation_compose(composition, self.private / 'compose.env')
        verify_scoped_first_delivery(lambda argv, data=None: command(self.agent, argv, data), compose, plan, approval)
        inputs.check_unchanged()
        return approval

    def admitted_scoped_preview(self, body, value):
        try:
            if not self.is_scoped_first_delivery(body['plan']) or not self.unused_frozen_preview(body, value):
                return False
            # Status must not consume authority or make a native call. Freeze/execute reverify it.
            inputs = Inputs(self.agent)
            if inputs.identity != body['inputs_sha256']:
                return False
            entry = body['plan']['after']['extensions'][scoped_first_delivery(body['plan'])]
            approval = inputs.first_delivery_approval(entry['manifest_sha256'])
            inputs.check_unchanged()
            return bool(approval)
        except (OSError, ValueError, KeyError, TypeError):
            return False

    def verify_billing_delivery(self, body, inputs):
        from community_paid_delivery import renewal_candidate
        from community_upgrade_docker import verify_billing_first_delivery

        plan = body['plan']
        require(self.agent.edition == 'community' and self.is_billing_first_delivery(plan)
                and inputs.baseline is not None and inputs.identity == body['inputs_sha256'],
                'Exact frozen Billing delivery required')
        entry = plan['after']['extensions']['official.billing']
        approval = inputs.first_delivery_approval(entry['manifest_sha256'])
        composition = composition_record(self.active_composition_path())
        compose = observation_compose(composition, self.private / 'compose.env')
        call = lambda argv, data=None: command(self.agent, argv, data)
        approval = renewal_candidate(inputs, entry['manifest_sha256'], approval, call, compose)
        verify_billing_first_delivery(call, compose, plan, approval)
        return approval

    def admitted_billing_preview(self, body, value):
        try:
            if not self.is_billing_first_delivery(body['plan']) or not self.unused_frozen_preview(body, value):
                return False
            entry = body['plan']['after']['extensions']['official.billing']
            inputs = Inputs(self.agent)
            if inputs.identity != body['inputs_sha256']:
                return False
            approval = inputs.first_delivery_approval(entry['manifest_sha256'])
            inputs.check_unchanged()
            return bool(approval)
        except (OSError, ValueError, KeyError, TypeError):
            return False

    def admit_platform_request(self, actor, preview_sha256):
        """Existing authenticated Apply entry point, including a frozen Billing first install."""
        body = record(self.preview_file)
        if body.get('actor') != actor or body.get('sha256') != preview_sha256:
            return False
        value, _ = self.current()
        if self.is_scoped_first_delivery(body['plan']):
            return self.admitted_scoped_preview(body, value)
        if self.is_billing_first_delivery(body['plan']):
            return self.admitted_billing_preview(body, value)
        return self.admitted_platform_preview(body, value)

    def status(self):
        value, _ = self.current()
        state = value['inventory']
        observation = {'sha256': value['sha256'], 'observed_at': value['observed_at'],
            'installation_id': state['installation_id'], 'platform': {**platform(state), 'version': None},
            'core_packages': state['core_packages'], 'extensions': [
                {'sku': sku, **item, 'registration': {'state': 'unavailable',
                 'reason': 'runtime_registration_attestation_unavailable'},
                 'entitlement': {'state': 'unavailable', 'reason': 'entitlement_authority_unavailable'}}
                for sku, item in sorted(state['extensions'].items())]}
        preview = None
        can_apply = False
        if self.preview_file.exists():
            body = record(self.preview_file)
            if body.get('observation_sha256') == value['sha256']:
                preview = self.public_preview(body)
                can_apply = (self.admitted_scoped_preview(body, value) if self.is_scoped_first_delivery(body['plan'])
                             else self.admitted_billing_preview(body, value)
                             if self.is_billing_first_delivery(body['plan']) else self.admitted_platform_preview(body, value))
        result = {'schema': SCHEMA, 'state': 'available', 'reason': None, 'observation': observation,
                  'releases': value['releases'], 'preview': preview, 'history': self.history(),
                  'capabilities': {'preview': True, 'freeze': True, 'apply': can_apply, 'bulk_apply': False}}
        if len(json.dumps(result).encode()) > LIMIT - 32768: raise Unavailable('projection_too_large')
        return result

    def execute(self, actor, preview_sha256, nonce):
        body, inputs = self.frozen(actor, preview_sha256)
        approval = (self.verify_scoped_delivery(body, inputs) if self.is_scoped_first_delivery(body['plan'])
                    else self.verify_billing_delivery(body, inputs)
                    if self.is_billing_first_delivery(body['plan']) else None)
        operation_id = secrets.token_hex(16)
        workspace = new_execution_workspace(self.agent.state, operation_id)
        self.stage_predecessor(body, workspace)
        host = self.agent.independent_host(inputs, body['plan'], workspace)
        if approval is not None:
            host.first_delivery_approval = approval
        # Edition adapter must bind the SAME operand to canonical admission.
        host.admit_independent_operand(body['plan'])
        plan = body['plan']
        host.observation_permits = self.permits
        host.bind_platform_observation(Path(inputs.data['installed']['record']), inputs.baseline or inputs.edge)
        inputs.check_unchanged()
        # Keep the exact approved catalog under this operation's custody. A
        # subsequent channel refresh cannot select the inputs for its inverse.
        snapshot = workspace / 'approved-host-inputs.json'
        with os.fdopen(os.open(snapshot, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600), 'wb') as stream:
            stream.write(inputs.raw)
            stream.flush()
            os.fsync(stream.fileno())
        directory = os.open(workspace, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            os.fsync(directory)
        finally:
            os.close(directory)
        with self.agent.guard:
            job_path = self.agent.state / 'job.json'
            if job_path.exists() or job_path.is_symlink():
                require(record(job_path).get('state') not in ('applying', 'downloading', 'interrupted'),
                        'Existing host operation requires resolution')
            # Consume the frozen review exactly once, separately from native
            # execution authority. It cannot mint or replace that authority.
            use_path = self.agent.state / 'frozen-plan-uses.json'
            uses = record(use_path) if use_path.exists() else {}
            require(body['sha256'] not in uses, 'Frozen plan was already consumed')
            uses[body['sha256']] = {'actor': actor, 'nonce': nonce, 'plan_sha256': plan['plan_sha256']}
            require(len(uses) <= 512, 'Frozen-plan journal requires archival')
            write(use_path, uses)
            kind = INDEPENDENT_PLATFORM if plan['operation'] == 'community-update' else INDEPENDENT_EXTENSION
            job = {'state': 'applying', 'actor': actor, 'approval_nonce': nonce, 'release': body['sha256'],
                   'operation_id': operation_id, 'operation_kind': kind}
            self.agent.save(**job)
        result = self.run_transaction(body, inputs, host, nonce)
        require(result.get('completed') is True, 'Independent transaction did not complete')
        self.agent.save(state='completed')
        return result

    def execute_recovery(self, nonce):
        """Run the separately approved inverse of the exact saved host operation."""
        require(matches(nonce, OPERATION), 'Separate recovery approval required')
        operation = self.permits.recovery_operation()
        require(nonce != operation['forward_approval_nonce'], 'Separate recovery approval required')
        plan, binding = operation['plan'], operation['binding']
        job = record(self.agent.state / 'job.json')
        require(job.get('operation_kind') in (INDEPENDENT_PLATFORM, INDEPENDENT_EXTENSION)
                and job.get('operation_id') == binding['operation_id'],
                'Canonical interrupted operation required')
        workspace = self.agent.state / ('independent-work-' + binding['operation_id'])
        info = workspace.lstat()
        require(operation['workspace'] == str(workspace) and workspace.resolve() == workspace
                and stat.S_ISDIR(info.st_mode) and info.st_uid == os.geteuid()
                and not info.st_mode & 0o077, 'Recovery workspace differs')
        body = self.permits.frozen_review(job, plan)
        inputs = Inputs(self.agent, recovery_workspace=workspace)
        require(inputs.identity == body['inputs_sha256'], 'Approved recovery artifacts changed')
        host = self.agent.independent_host(inputs, plan, workspace)
        host.admit_independent_operand(plan)
        host.observation_permits = self.permits
        host.bind_platform_observation(Path(inputs.data['installed']['record']), inputs.baseline or inputs.edge)
        inputs.check_unchanged()
        result = self.run_transaction(body, inputs, host, operation['forward_approval_nonce'], recovery_nonce=nonce)
        require(result.get('recovered') is True, 'Independent recovery did not complete')
        return result

    def run_transaction(self, body, inputs, host, nonce, *, recovery_nonce=None):
        plan = body['plan']
        kwargs = {'operation': plan['operation'], 'approval_nonce': nonce}
        if recovery_nonce is not None:
            kwargs['recovery_nonce'] = recovery_nonce
        target = plan['after']
        if plan['operation'] == 'community-update':
            target = platform(target)
            kwargs.update(edge=inputs.edge, community_signer=self.agent.fingerprint)
        else:
            skus = [inputs.manifests[sha]['sku'] for sha in body['selection']]
            if len(skus) == 1:
                kwargs['sku'] = skus[0]
            else:
                kwargs['skus'] = skus
        return apply_independent(self.private, host.work, host, inputs.extensions, inputs.signers,
                                 plan['before'], target, **kwargs)
