"""Materialize a verified per-runtime seed for the existing coordinator.

This does not authorize an inverse, enroll a mount, start a container, or reopen
traffic. The caller must hold the same recovery lock/approval and bind this
overlay atomically with the authenticated predecessor images and packages.
"""
import hashlib
from copy import deepcopy
import json
import os
from pathlib import Path
import stat
import re
import tarfile
import tempfile

from community_compatibility import unique_fields
from community_observation import private_bytes
from community_preservation import Admission, HEX, capture_subjects, file_digest, write_restore_stream
from community_update_plan import require


TARGET = '/opt/aiblue/recovery'


def verified_checkpoint(work, receipt, *, stage=None):
    """Bind extracted subjects to the exact retained encrypted/plaintext bytes.

    Decryption remains the existing authenticated backup mechanism. A directory
    called recovery-verified, or a boolean supplied by a caller, is insufficient.
    """
    work = Path(work)
    require(isinstance(receipt.get('archive'), str)
            and re.fullmatch(r'backup-[a-f0-9]{32}\.enc', receipt['archive'])
            and isinstance(receipt.get('sha256'), str) and HEX.fullmatch(receipt['sha256'])
            and isinstance(receipt.get('payload_sha256'), str) and HEX.fullmatch(receipt['payload_sha256']),
            'Exact authenticated backup byte identities required')
    encrypted = work / receipt['archive']
    stage = work / 'recovery-verified' if stage is None else Path(stage)
    info = stage.lstat()
    require(stage.resolve() == stage and stage.parent == work
            and (stage.name == 'recovery-verified' or stage.name.startswith('.recovery-preflight-'))
            and stat.S_ISDIR(info.st_mode) and info.st_uid == os.geteuid() and not info.st_mode & 0o077,
            'Protected authenticated checkpoint staging required')
    payload = stage / 'payload.tar'
    checkpoint = stage / 'preservation'
    for path, digest in ((encrypted, receipt['sha256']), (payload, receipt['payload_sha256'])):
        require(path.resolve() == path and stat.S_ISREG(path.lstat().st_mode)
                and file_digest(path) == digest, 'Retained recovery bytes differ')
    raw = private_bytes(checkpoint / 'manifest.json')
    require(hashlib.sha256(raw).hexdigest() == receipt.get('preservation_manifest_sha256'),
            'Retained checkpoint manifest differs')
    manifest = json.loads(raw, object_pairs_hook=unique_fields)
    require(type(manifest) is dict and type(manifest.get('captured')) is dict, 'Captured checkpoint subjects required')
    wanted = {'preservation/manifest.json': hashlib.sha256(raw).hexdigest()}
    for key in manifest['captured']:
        require(isinstance(key, str) and HEX.fullmatch(key), 'Exact checkpoint subject key required')
        path = checkpoint / (key + '.tar')
        require(not path.is_symlink(), 'Checkpoint subject symlink refused')
        expected = manifest['captured'][key]
        require(type(expected) is dict and file_digest(path) == expected.get('archive_sha256'),
                'Captured recovery subject differs')
        wanted['preservation/' + key + '.tar'] = expected['archive_sha256']
    seen = set()
    with tarfile.open(payload, 'r:') as source:
        for member in source:
            if member.name not in wanted:
                continue
            require(member.name not in seen and member.isfile(), 'Duplicate or nonregular recovery subject')
            seen.add(member.name)
            digest = hashlib.sha256()
            with source.extractfile(member) as stream:
                for block in iter(lambda: stream.read(1024 * 1024), b''):
                    digest.update(block)
            require(digest.hexdigest() == wanted[member.name], 'Extracted recovery subject differs from payload')
    require(seen == set(wanted) and file_digest(payload) == receipt['payload_sha256'],
            'Recovery payload coverage changed')
    return checkpoint


def materialize_recovery_bootstrap(admission, checkpoint, manifest_sha256, parent):
    """Create immutable seeds from the SAME authenticated checkpoint subjects.

    Admission is the original protected, descriptor-bound host observation.
    manifest_sha256 comes from the authenticated backup receipt, never PHP.
    v1 captures remain valid historical evidence but cannot invent the original
    process needed for a pre-boot tmpfs restore.
    """
    require(isinstance(admission, Admission) and bool(admission.processes)
            and isinstance(manifest_sha256, str) and HEX.fullmatch(manifest_sha256),
            'Authenticated original process and checkpoint digest required')
    checkpoint, parent = Path(checkpoint), Path(parent)
    for path in (checkpoint, parent):
        info = path.lstat()
        require(path.resolve() == path and stat.S_ISDIR(info.st_mode)
                and info.st_uid == os.geteuid() and not info.st_mode & 0o077,
                'Owner-only recovery materialization required')
    raw = private_bytes(checkpoint / 'manifest.json')
    require(hashlib.sha256(raw).hexdigest() == manifest_sha256, 'Checkpoint manifest bytes differ')
    recorded = json.loads(raw, object_pairs_hook=unique_fields)
    expected = capture_subjects(admission, durable=recorded.get('schema') == 'aiblue.community.preservation-capture.v3')
    require(type(recorded) is dict and set(recorded) == set(expected) | {'captured', 'live_recovery_verified'}
            and {k: recorded[k] for k in expected} == expected
            and recorded['live_recovery_verified'] is False
            and type(recorded['captured']) is dict and set(recorded['captured']) == set(expected['subjects']),
            'Checkpoint footprint differs from authenticated capture')
    # Verify every persistent AND ephemeral subject before publishing any seed.
    for key, receipt in recorded['captured'].items():
        source = checkpoint / (key + '.tar')
        info = source.lstat()
        require(stat.S_ISREG(info.st_mode) and not info.st_mode & 0o077 and info.st_uid == os.geteuid()
                and file_digest(source) == receipt['archive_sha256'], 'Checkpoint subject bytes differ')
    # The container reads its own seed as its original numeric identity. Refuse
    # an unprivileged materializer that cannot establish that file ownership.
    for process in admission.processes.values():
        require(os.geteuid() == 0 or (process['uid'], process['gid']) == (os.geteuid(), os.getegid()),
                'Runtime seed numeric ownership cannot be established')
    root = Path(tempfile.mkdtemp(prefix='.recovery-seeds-', dir=parent))
    restore = Path(__file__).with_name('community_restore_payload.php').read_bytes()
    bootstrap = Path(__file__).with_name('community_runtime_bootstrap.php').read_bytes()
    services = {}
    seeds = {}
    for key, subject in expected['subjects'].items():
        if subject['identity']['type'] != 'tmpfs':
            continue
        attachment, = subject['attachments']
        service = attachment['service']
        require(service not in services and service in admission.processes, 'Unique original runtime seed required')
        process = admission.processes[service]
        directory = root / service
        directory.mkdir(mode=0o700)
        framed = write_restore_stream(checkpoint / (key + '.tar'), directory / 'state.bin',
                                      recorded['captured'][key], root / (service + '.verification'))
        require(framed['root_kind'] == 'directory', 'Runtime cache must be a directory')
        (directory / 'restore.php').write_bytes(restore)
        (directory / 'bootstrap.php').write_bytes(bootstrap)
        manifest = {'schema': 'aiblue.community.runtime-recovery-seed.v1',
                    'plan_sha256': admission.context['plan_sha256'],
                    'installation_id': admission.context['installation_id'], 'service': service,
                    'stream_sha256': framed['stream_sha256'],
                    'restore_sha256': hashlib.sha256(restore).hexdigest(),
                    'bootstrap_sha256': hashlib.sha256(bootstrap).hexdigest(), **process}
        body = json.dumps(manifest, sort_keys=True, separators=(',', ':')).encode()
        (directory / 'manifest.json').write_bytes(body)
        for path in directory.iterdir():
            if os.geteuid() == 0:
                os.chown(path, process['uid'], process['gid'])
            path.chmod(0o400)
            actual = path.lstat()
            require((actual.st_uid, actual.st_gid) == (process['uid'], process['gid']),
                    'Runtime seed file ownership differs')
        if os.geteuid() == 0:
            os.chown(directory, process['uid'], process['gid'])
        directory.chmod(0o500)
        digest = hashlib.sha256(body).hexdigest()
        services[service] = {'entrypoint': ['/usr/local/bin/php', TARGET + '/bootstrap.php'],
                             'command': [], 'user': str(process['uid']) + ':' + str(process['gid']),
                             'working_dir': process['working_directory'],
                             'volumes': [{'type': 'bind', 'source': str(directory), 'target': TARGET,
                                          'read_only': True, 'bind': {'create_host_path': False}}],
                             'environment': {'AIBLUE_RECOVERY_SEED_SHA256': digest}}
        seeds[service] = {'path': str(directory), 'manifest_sha256': digest,
                         'stream_sha256': framed['stream_sha256'], 'original_process': process,
                         'subject_sha256': key}
    require(set(services) == set(admission.processes), 'Incomplete runtime cache seed cohort')
    # Atomic descriptor selection remains owned by the one host coordinator.
    return root, {'services': services}, seeds


def recovery_descriptor_value(descriptor, registry, packages, images, plan, seed_overlay, seeds):
    """Revalidate images, BEFORE packages and seeds without writing a descriptor.

    images comes from the authenticated predecessor host composition. This
    function performs no image load, container start, runtime mutation or traffic
    release. An interrupted publication remains an inflight restore in the one
    coordinator journal and requires reconciliation; it is never overwritten.
    """
    from community_runtime_composition import runtime_descriptor

    descriptor = Path(descriptor)
    result = runtime_descriptor(descriptor.parent, registry, packages, images, plan, side='before')
    require(type(seeds) is dict and type(seed_overlay) is dict and set(seed_overlay) == {'services'}
            and type(seed_overlay['services']) is dict
            and set(seeds) == set(seed_overlay['services']) == set(packages['services']),
            'Exact recovery runtime seed cohort required')
    roots = set()
    for service, seed in seeds.items():
        require(type(seed) is dict and set(seed) == {
            'path', 'manifest_sha256', 'stream_sha256', 'original_process', 'subject_sha256'},
            'Exact staged recovery seed binding required')
        directory = Path(seed['path'])
        process = seed['original_process']
        require(type(process) is dict and set(process) == {
            'executable', 'argv', 'uid', 'gid', 'working_directory'}, 'Exact original runtime process required')
        require(directory.resolve() == directory and directory.name == service
                and directory.parent.parent == descriptor.parent
                and directory.parent.name.startswith('.recovery-seeds-'),
                'Recovery seed outside private transaction workspace')
        roots.add(directory.parent)
        root_info = directory.parent.lstat()
        require(stat.S_ISDIR(root_info.st_mode) and root_info.st_uid == os.geteuid()
                and not root_info.st_mode & 0o077, 'Protected recovery seed parent required')
        info = directory.lstat()
        require(stat.S_ISDIR(info.st_mode) and stat.S_IMODE(info.st_mode) == 0o500
                and (info.st_uid, info.st_gid) == (process['uid'], process['gid']),
                'Recovery seed directory is mutable or has wrong ownership')
        require({p.name for p in directory.iterdir()} == {'manifest.json', 'state.bin', 'restore.php', 'bootstrap.php'},
                'Unexpected recovery seed subjects')
        for path in directory.iterdir():
            info = path.lstat()
            require(stat.S_ISREG(info.st_mode) and stat.S_IMODE(info.st_mode) == 0o400
                    and (info.st_uid, info.st_gid) == (process['uid'], process['gid']),
                    'Recovery seed file is mutable or has wrong ownership')
        raw = (directory / 'manifest.json').read_bytes()
        require(hashlib.sha256(raw).hexdigest() == seed['manifest_sha256'], 'Staged recovery seed manifest changed')
        manifest = json.loads(raw, object_pairs_hook=unique_fields)
        require(manifest['plan_sha256'] == plan['plan_sha256']
                and manifest['installation_id'] == plan['before']['installation_id'] and manifest['service'] == service
                and {key: manifest[key] for key in process} == process
                and manifest['stream_sha256'] == seed['stream_sha256']
                and file_digest(directory / 'state.bin') == seed['stream_sha256']
                and file_digest(directory / 'restore.php') == manifest['restore_sha256']
                == file_digest(Path(__file__).with_name('community_restore_payload.php'))
                and file_digest(directory / 'bootstrap.php') == manifest['bootstrap_sha256']
                == file_digest(Path(__file__).with_name('community_runtime_bootstrap.php')),
                'Recovery seed code, identity or original process changed')
        expected = {'entrypoint': ['/usr/local/bin/php', TARGET + '/bootstrap.php'], 'command': [],
                    'user': str(process['uid']) + ':' + str(process['gid']),
                    'working_dir': process['working_directory'],
                    'volumes': [{'type': 'bind', 'source': str(directory), 'target': TARGET,
                                 'read_only': True, 'bind': {'create_host_path': False}}],
                    'environment': {'AIBLUE_RECOVERY_SEED_SHA256': seed['manifest_sha256']}}
        require(seed_overlay['services'][service] == expected, 'Recovery seed descriptor changed')
        entry = deepcopy(result['services'][service])
        entry['volumes'] += expected['volumes']
        entry['environment'].update(expected['environment'])
        entry.update({k: expected[k] for k in ('entrypoint', 'command', 'user', 'working_dir')})
        result['services'][service] = entry
    require(len(roots) == 1, 'Mixed recovery seed operations refused')
    return result


def bind_recovery_descriptor(descriptor, registry, packages, images, plan, seed_overlay, seeds):
    """Publish the validated complete descriptor with exactly one rename."""
    from community_upgrade import write
    descriptor = Path(descriptor)
    require(not descriptor.exists() and not descriptor.is_symlink(), 'Existing recovery descriptor requires reconciliation')
    result = recovery_descriptor_value(descriptor, registry, packages, images, plan, seed_overlay, seeds)
    write(descriptor, result)
    return file_digest(descriptor)


COLD_PROCESS = ('{"entrypoint":{{json .Config.Entrypoint}},"command":{{json .Config.Cmd}},'
                '"user":{{json .Config.User}},"cwd":{{json .Config.WorkingDir}}}')
COLD_EXPOSURE = ('{"ports":{{json .HostConfig.PortBindings}},'
                 '"network_mode":{{json .HostConfig.NetworkMode}}}')
PREPARED_PATH = '/tmp/aiblue-recovery-ready.json'
PREPARED_PROBE = (
    '$p="' + PREPARED_PATH + '";$s=lstat($p);'
    'if(!$s||is_link($p)||realpath($p)!==$p||($s["mode"]&0170000)!==0100000'
    '||($s["mode"]&07777)!==0600||$s["uid"]!==posix_geteuid()'
    '||$s["gid"]!==posix_getegid()||$s["size"]<1||$s["size"]>65536){exit(74);}'
    '$r=file_get_contents($p,false,null,0,65537);'
    'if(!is_string($r)||strlen($r)>65536||strlen($r)!==$s["size"]){exit(74);}echo $r;'
)


def verify_prepared_runtimes(composition_path, call, admission, seeds, *, env_file=None):
    """Read actual per-container pre-exec receipts with public ingress closed.

    The root coordinator must first rederive and validate the combined recovery
    descriptor and retained checkpoint under its existing lock/authorization.
    This helper only reads; it neither starts a container nor attests data
    restoration, original process health, entitlement or readiness by itself.
    """
    from community_docker_inventory import composition_record, observation_compose, verify_docker_composition
    from community_preservation import MOUNTS, normalize_mounts

    require(isinstance(admission, Admission) and set(seeds) == set(admission.processes),
            'Exact original runtime seed cohort required')
    record = composition_record(composition_path)
    require('edge' in record['services'] and record['inventory']['installation_id'] == admission.context['installation_id'],
            'Authenticated public ingress and original installation required')
    kwargs = {'project': record['project'], 'services': tuple(record['services']),
              'stopped': ('edge',), 'env_file': env_file}
    _, containers = verify_docker_composition(composition_path, call, **kwargs)
    compose = observation_compose(record, env_file)
    # Do this for the whole cohort before executing even the fixed read-only
    # probe. An extra published port or host/shared namespace defeats closure.
    for service, cid in containers.items():
        exposure = json.loads(call(['docker', 'inspect', '--format', COLD_EXPOSURE, cid]), object_pairs_hook=unique_fields)
        require(type(exposure) is dict and set(exposure) == {'ports', 'network_mode'}
                and isinstance(exposure['network_mode'], str) and exposure['network_mode'] != 'host'
                and not exposure['network_mode'].startswith('container:')
                and (service == 'edge' or exposure['ports'] in (None, {})),
                'Public ingress is not closed during runtime verification')
    receipts = {}
    for service, seed in seeds.items():
        cid, process = containers[service], admission.processes[service]
        actual = json.loads(call(['docker', 'inspect', '--format', COLD_PROCESS, cid]), object_pairs_hook=unique_fields)
        require(type(actual) is dict and set(actual) == {'entrypoint', 'command', 'user', 'cwd'}
                and actual['entrypoint'] == ['/usr/local/bin/php', TARGET + '/bootstrap.php']
                and actual['command'] in (None, [])
                and actual['user'] == str(process['uid']) + ':' + str(process['gid'])
                and actual['cwd'] == process['working_directory'], 'Restored runtime invocation differs')
        mounts = normalize_mounts(call(['docker', 'inspect', '--format', MOUNTS, cid]))
        expected_mount = {'target': TARGET, 'type': 'bind', 'source': seed['path'], 'read_only': True}
        require([m for m in mounts if m['target'] == TARGET] == [expected_mount]
                and not any(m['target'].startswith(TARGET + '/') for m in mounts),
                'Recovery seed mount is missing, writable or shadowed')
        state = Path(seed['path']) / 'state.bin'
        require(file_digest(state) == seed['stream_sha256'], 'Runtime seed stream changed')
        with state.open('rb') as stream:
            header = stream.readline(4194305)
        require(header.endswith(b'\n') and len(header) <= 4194304, 'Bounded runtime seed metadata required')
        framed = json.loads(header, object_pairs_hook=unique_fields)
        require(type(framed) is dict and framed.get('schema') == 'aiblue.community.restore-stream.v1'
                and framed.get('root_kind') == 'directory' and type(framed.get('entries')) is list
                and 0 < len(framed['entries']) <= 100000
                and all(type(e) is dict and type(e.get('bytes')) is int and e['bytes'] >= 0
                        for e in framed['entries']), 'Exact runtime seed entry metadata required')
        process_value = {key: process[key] for key in ('executable', 'argv', 'uid', 'gid', 'working_directory')}
        expected = {'schema': 'aiblue.community.runtime-recovery-prepared.v1',
                    'plan_sha256': admission.context['plan_sha256'],
                    'installation_id': admission.context['installation_id'], 'service': service,
                    'stream_sha256': seed['stream_sha256'],
                    'process_sha256': hashlib.sha256(json.dumps(process_value, separators=(',', ':')).encode()).hexdigest(),
                    'restored': {'restored': True, 'entry_count': len(framed['entries']),
                                 'bytes': sum(e['bytes'] for e in framed['entries'])}}
        raw = call(compose + ['exec', '-T', '--user', actual['user'], service, 'php', '-r', PREPARED_PROBE])
        require(isinstance(raw, bytes) and 0 < len(raw) <= 65536
                and json.loads(raw, object_pairs_hook=unique_fields) == expected,
                'Runtime prepared receipt does not match its original seed')
        receipts[service] = {'container_id': cid, 'prepared_sha256': hashlib.sha256(raw).hexdigest()}
    _, final = verify_docker_composition(composition_path, call, **kwargs)
    require(final == containers, 'Runtime cohort changed during cold boot verification')
    return receipts
