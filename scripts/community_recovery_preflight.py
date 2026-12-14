"""Read-only checkpoint authentication before the canonical recovery quiesce."""
from copy import deepcopy
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import stat
import tarfile

from community_compatibility import unique_fields
from community_docker_inventory import composition_record
from community_observation import AUTHORIZATION, HEX, OPERATION, digest, private_bytes, record
from community_preservation import Admission, capture_subjects
from community_recovery_bootstrap import verified_checkpoint
from community_runtime_composition import map_preservation_targets
from community_update_plan import require


def extract_required(payload, stage, *, edition='community'):
    """Extract ONLY fixed metadata and named opaque subjects into new staging.

    Never extract a SQL dump, executable host tools, symlink or arbitrary archive
    path. Data/objects remain inside the authenticated payload for the inverse.
    """
    required = {'preservation/manifest.json', 'host-configuration/preservation-admission.json',
                'host-configuration/composition.json', 'host-configuration/runtime.env',
                'host-configuration/compose.env'}
    require(edition in ('community', 'full'), 'Exact recovery edition required')
    if edition == 'full':
        required.add('host-configuration/current-release.json')
    else:
        required.update(('host-configuration/bootstrap.json', 'host-configuration/operational.json'))
    names = set()
    with tarfile.open(payload, 'r:') as source:
        manifest_members = []
        for number, member in enumerate(source):
            require(number < 200000, 'Checkpoint outer member limit exceeded')
            if member.name == 'preservation/manifest.json':
                manifest_members.append(member)
        require(len(manifest_members) == 1 and manifest_members[0].isfile()
                and 0 < manifest_members[0].size <= 1048576, 'Durable checkpoint manifest required')
        raw = source.extractfile(manifest_members[0]).read()
        value = json.loads(raw, object_pairs_hook=unique_fields)
        require(type(value) is dict and value.get('schema') == 'aiblue.community.preservation-capture.v3'
                and type(value.get('captured')) is dict and 0 < len(value['captured']) <= 512,
                'Checkpoint lacks durable original observation; no inference permitted')
        for key in value['captured']:
            require(isinstance(key, str) and HEX.fullmatch(key), 'Invalid captured subject identity')
            required.add('preservation/' + key + '.tar')
        seen = set()
        for member in source.members:
            if member.name in ('database.dump', 'objects.tar'):
                require(member.isfile() and member.name not in names, 'Exact opaque data subjects required')
                names.add(member.name)
            if member.name not in required:
                continue
            require(member.name not in seen and member.isfile() and 0 <= member.size <= 1024 ** 3,
                    'Duplicate or unsafe recovery subject')
            seen.add(member.name)
            target = stage / member.name
            target.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
            fd = os.open(target, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
            with os.fdopen(fd, 'wb') as out, source.extractfile(member) as stream:
                shutil.copyfileobj(stream, out)
                out.flush()
                os.fsync(out.fileno())
        require(seen == required and names == {'database.dump', 'objects.tar'}, 'Incomplete checkpoint coverage')


def verify_host_layout(host, plan, permits, composition):
    require(private_bytes(permits.private / 'compose.env') == private_bytes(host / 'compose.env'),
            'Current host configuration differs from the original checkpoint')
    project = composition['project']
    if permits.edition == 'full':
        original = record(host / 'current-release.json')
        current = record(permits.private / 'current-release.json')
        require(all(marker.get('edition') == 'full' and marker.get('project') == project
                    for marker in (original, current)), 'Original Full host project differs')
        before, after = plan['before'], plan['after']
        require((original.get('to'), original.get('manifest')) == (before['source_sha'], before['package_sha256'])
                and (current.get('to'), current.get('manifest')) in (
                    (before['source_sha'], before['package_sha256']),
                    (after['source_sha'], after['package_sha256'])),
                'Full release marker differs from the authenticated recovery endpoints')
        return

    for name in ('bootstrap.json', 'operational.json'):
        require(private_bytes(permits.private / name) == private_bytes(host / name),
                'Current host configuration differs from the original checkpoint')
    require(private_bytes(permits.installation / '.env') == private_bytes(host / 'compose.env')
            and record(host / 'bootstrap.json').get('project') == project,
            'Original host project or Compose environment differs')


def original_admission(stage, plan, permits):
    """Rehydrate the recorded readback; do not perform or fabricate a live one."""
    stage = Path(stage)
    manifest = json.loads(private_bytes(stage / 'preservation/manifest.json'), object_pairs_hook=unique_fields)
    original = manifest.get('original_observation')
    require(type(original) is dict and set(original) == {
        'record_sha256', 'composition_sha256', 'context', 'services', 'targets', 'processes'},
        'Durable original admission required')
    host = stage / 'host-configuration'
    raw = private_bytes(host / 'preservation-admission.json')
    profile = json.loads(raw, object_pairs_hook=unique_fields)
    composition_raw = private_bytes(host / 'composition.json')
    composition = composition_record(host / 'composition.json')
    context = original['context']
    require(type(context) is dict and set(context) == {'schema', 'installation_id', 'operation_id', 'phase',
        'purpose', 'candidate_subject_sha256', 'plan_sha256', 'origin'}
        and context['schema'] == AUTHORIZATION and context['phase'] == 'before'
        and context['purpose'] == 'community-installed-state'
        and context['plan_sha256'] == plan['plan_sha256']
        and isinstance(context['operation_id'], str) and OPERATION.fullmatch(context['operation_id'])
        and isinstance(context['candidate_subject_sha256'], str) and HEX.fullmatch(context['candidate_subject_sha256'])
        and type(context['origin']) is dict and set(context['origin']) == {
            'job_binding_sha256', 'installation_environment_sha256'}, 'Original observation context differs')
    installation, environment = permits.identity()
    job = json.loads(private_bytes(permits.state / 'job.json'), object_pairs_hook=unique_fields)
    require(context['installation_id'] == installation == plan['before']['installation_id']
            and context['origin']['installation_environment_sha256'] == environment
            == hashlib.sha256(private_bytes(host / 'runtime.env')).hexdigest()
            and digest(job.get('observation_binding')) == context['origin']['job_binding_sha256'],
            'Original installation, environment or operation binding differs')
    verify_host_layout(host, plan, permits, composition)
    require(hashlib.sha256(raw).hexdigest() == original['record_sha256']
            and hashlib.sha256(composition_raw).hexdigest() == original['composition_sha256']
            and composition['inventory'] == plan['before']
            and type(profile) is dict and set(profile) == {'schema', 'installation_id',
                'installation_environment_sha256', 'plan_sha256', 'composition_sha256', 'private_mounts', 'processes'}
            and profile['schema'] == 'aiblue.community.preservation-admission.v2'
            and profile['installation_id'] == installation and profile['plan_sha256'] == plan['plan_sha256']
            and profile['installation_environment_sha256'] == environment
            and profile['composition_sha256'] == original['composition_sha256']
            and original['processes'] == profile['processes'] and bool(original['processes'])
            and type(original['services']) is dict
            and set(original['services']) == set(profile['private_mounts']) == set(original['processes']) | {'redis'},
            'Original protected composition or process admission differs')
    containers = set()
    for service, state in original['services'].items():
        require(type(state) is dict and set(state) == {'container_id', 'mounts', 'private_mounts'}
                and isinstance(state['container_id'], str) and HEX.fullmatch(state['container_id'])
                and state['container_id'] not in containers and type(state['mounts']) is list
                and state['private_mounts'] == profile['private_mounts'][service]
                and all(mount in state['mounts'] for mount in state['private_mounts']),
                'Incomplete original container or mount readback')
        containers.add(state['container_id'])
    # This is validation of recorded target metadata, not a new PHP observation.
    targets = original['targets']
    require(type(targets) is list, 'Recorded preservation targets required')
    projection = {'schema': 'aiblue.community-installed-state.v2', 'installation_id': installation,
                  'core_packages': plan['before']['core_packages'], 'extensions': plan['before']['extensions'],
                  'preservation_targets': [{key: t[key] for key in ('container_path', 'kind', 'purpose')} for t in targets]}
    require(map_preservation_targets(projection, original['services']['app']['private_mounts'],
                                     original['services']['app']['mounts']) == targets,
            'Recorded preservation target mapping differs')
    admission = Admission(original['record_sha256'], original['composition_sha256'], deepcopy(context),
                          deepcopy(original['services']), tuple(deepcopy(targets)), deepcopy(original['processes']))
    expected = capture_subjects(admission, durable=True)
    require(set(manifest) == set(expected) | {'captured', 'live_recovery_verified'}
            and {key: manifest[key] for key in expected} == expected
            and manifest['live_recovery_verified'] is False
            and set(manifest['captured']) == set(expected['subjects']), 'Original capture binding differs')
    return admission


def authenticate_checkpoint(host, plan):
    """Decrypt and admit the original snapshot BEFORE any quiesce or restore."""
    from community_preservation import file_digest

    require(host.runtime_plan == plan and getattr(host, 'recovery_authorization', None),
            'Authenticated recovery operation required')
    host.observation_permits.validate_recovery(host.recovery_authorization)
    for path in (host.private, host.work):
        info = path.lstat()
        require(path.resolve() == path and stat.S_ISDIR(info.st_mode) and info.st_uid == os.geteuid()
                and not info.st_mode & 0o077, 'Protected recovery workspace required')
    journal = record(host.private / 'upgrade.json')
    require(journal.get('identity', {}).get('plan_sha256') == plan['plan_sha256']
            and 'backup' in journal.get('steps', []) and not journal.get('recovery') and not journal.get('recovered'),
            'Original backed-up transaction required before quiesce')
    receipt = record(host.work / 'backup-receipt.json')
    require(getattr(host, 'installed_platform_source', host.old.get('source_sha')) == plan['before']['source_sha'],
            'Authenticated predecessor package required')
    expected = getattr(host, 'signed_preservation_sha256', None)
    if expected is not None:
        require(hashlib.sha256(private_bytes(host.private / 'preservation-admission.json')).hexdigest() == expected,
                'Signed preservation authority changed before restore')
    runtime = host.backup_runtime()
    require(receipt.get('backup_runtime_image') == runtime
            and isinstance(receipt.get('archive'), str) and re.fullmatch(r'backup-[a-f0-9]{32}\.enc', receipt['archive'])
            and isinstance(receipt.get('sha256'), str) and HEX.fullmatch(receipt['sha256'])
            and isinstance(receipt.get('payload_sha256'), str) and HEX.fullmatch(receipt['payload_sha256']),
            'Exact backup runtime and byte identities required')
    encrypted = host.work / receipt['archive']
    require(encrypted.resolve() == encrypted and stat.S_ISREG(encrypted.lstat().st_mode)
            and file_digest(encrypted) == receipt['sha256'], 'Retained encrypted checkpoint differs')
    reserve = 8 * 1024 ** 3 + 6 * encrypted.stat().st_size
    docker_root = Path(host.call(['docker', 'info', '--format', '{{.DockerRootDir}}']).decode().strip())
    require(docker_root.is_absolute() and shutil.disk_usage(host.work).free >= reserve
            and shutil.disk_usage(docker_root).free >= reserve,
            'Recovery requires its reserved checkpoint staging capacity')
    key = host.work.parent / (host.work.name + '.backup-key')
    key_info = key.lstat()
    require(key.resolve() == key and stat.S_ISREG(key_info.st_mode) and key_info.st_uid == os.geteuid()
            and not key_info.st_mode & 0o077 and key_info.st_size == 32, 'Separate protected backup key required')
    destination = host.work / 'recovery-verified'
    require(not destination.exists() and not destination.is_symlink(), 'Existing recovery staging requires reconciliation')
    import tempfile
    stage = Path(tempfile.mkdtemp(prefix='.recovery-preflight-', dir=host.work))
    require(not any(':' in str(path) for path in (stage, key, encrypted)),
            'Unsupported backup mount transport encoding')
    helper = ['docker', 'run', '--rm', '--pull', 'never', '--network', 'none', '--read-only', '--cap-drop', 'ALL',
              '--user', str(os.getuid()) + ':' + str(os.getgid()),
              '-v', str(stage) + ':/recovery', '-v', str(key) + ':/key:ro',
              '-v', str(encrypted) + ':/encrypted:ro', '--entrypoint', 'php', runtime,
              'scripts/backup-crypt.php', 'decrypt', '/key', '/encrypted', '/recovery/payload.tar']
    host.call(helper)
    payload = stage / 'payload.tar'
    require(file_digest(payload) == receipt['payload_sha256'], 'Authenticated checkpoint plaintext differs')
    extract_required(payload, stage, edition=host.observation_permits.edition)
    admission = original_admission(stage, plan, host.observation_permits)
    # Validate decrypted/extracted bytes before publishing the fixed staging
    # pointer. Existing verifier reads only immutable byte identities/subjects.
    verified_checkpoint(host.work, receipt, stage=stage)
    host.observation_permits.validate_recovery(host.recovery_authorization)
    require(not destination.exists() and not destination.is_symlink(), 'Recovery staging changed before publication')
    os.replace(stage, destination)
    host.recovery_original_admission = admission
    return admission
