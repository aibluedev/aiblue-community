"""Private checkpoint admission for the existing single-host coordinator.

The protected host records are outputs of installation/package admission, never
PHP input. This module cannot enroll a mount or turn a rendered path into trust.
All observations deliberately omit environment values and file contents.
"""
from dataclasses import dataclass, field
from copy import deepcopy
import hashlib
import json
import math
import os
from pathlib import Path, PurePosixPath
import re
import stat
import shutil
import tarfile

from community_compatibility import unique_fields
from community_docker_inventory import composition_record, descriptor_files, INSPECT
from community_observation import private_bytes
from community_runtime_composition import CONFIG_CACHE, map_preservation_targets
from community_update_plan import require


SCHEMA = 'aiblue.community.preservation-admission.v1'
HEX = re.compile(r'[a-f0-9]{64}\Z')
MOUNTS = '{"mounts":{{json .Mounts}},"tmpfs":{{json .HostConfig.Tmpfs}}}'
VOLUME = ('{"name":{{json .Name}},"driver":{{json .Driver}},'
          '"options":{{json .Options}},"scope":{{json .Scope}}}')
PROCESS = ('{"executable":{{json .Path}},"argv":{{json .Args}},'
           '"user":{{json .Config.User}},"working_directory":{{json .Config.WorkingDir}}}')


def canonical(path):
    return (isinstance(path, str) and path.startswith('/') and not path.startswith('//')
            and path != '/' and str(PurePosixPath(path)) == path
            and '..' not in PurePosixPath(path).parts
            and not any(ord(c) < 32 or ord(c) == 127 for c in path))


def private_target(path):
    denied = ('/var/www/html/public', '/run/aiblue-updates', '/opt/aiblue/recovery', '/opt/aiblue/official-packages',
              '/opt/aiblue/official-packages.registry.json', '/proc', '/sys', '/dev')
    return canonical(path) and not any(
        path == root or PurePosixPath(root) in PurePosixPath(path).parents
        or PurePosixPath(path) in PurePosixPath(root).parents for root in denied)


def normalize_mounts(raw):
    """Normalize both Docker mount fields without inventing or overriding a target."""
    require(isinstance(raw, bytes) and 0 < len(raw) <= 262144, 'Bounded mount readback required')
    try:
        observed = json.loads(raw, object_pairs_hook=unique_fields)
        if type(observed) is dict:
            require(set(observed) == {'mounts', 'tmpfs'}, 'Exact Docker mount projection required')
            rows = observed['mounts']
            tmpfs = observed['tmpfs']
            require(type(rows) is list and (tmpfs is None or type(tmpfs) is dict),
                    'Invalid Docker tmpfs readback')
            for target, options in (tmpfs or {}).items():
                require(canonical(target) and type(options) is str and len(options) <= 1024
                        and not any(ord(char) < 32 or ord(char) == 127 for char in options),
                        'Invalid Docker tmpfs readback')
                access = set(options.split(',')) & {'ro', 'rw'}
                require(len(access) <= 1, 'Conflicting Docker tmpfs access')
                rows.append({'Type': 'tmpfs', 'Destination': target, 'RW': 'ro' not in access})
        else:
            rows = observed
        require(type(rows) is list, 'Mount readback required')
        result = []
        for row in rows:
            kind = row['Type']
            source = row.get('Name') if kind == 'volume' else row.get('Source', '')
            require(kind in ('volume', 'bind', 'tmpfs') and canonical(row['Destination'])
                    and type(row['RW']) is bool and isinstance(source, str), 'Unsupported mount readback')
            if kind == 'volume':
                require(re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]*', source), 'Exact volume identity required')
            elif kind == 'bind':
                require(canonical(source), 'Canonical bind readback required')
            else:
                require(not source, 'Unexpected tmpfs source')
            result.append({'target': row['Destination'], 'type': kind, 'source': source,
                           'read_only': not row['RW']})
        require(len({r['target'] for r in result}) == len(result), 'Duplicate observed mount target')
        # Docker mount tables are keyed by destination. Inspection order is not persistent identity.
        return sorted(result, key=lambda mount: mount['target'])
    except (KeyError, TypeError, UnicodeError, json.JSONDecodeError):
        raise ValueError('Invalid mount readback; private output withheld') from None


def authenticate_platform_admission(permits, plan, composition_path, public_key, fingerprint):
    """Verify the release-signed copy of the existing private preservation profile."""
    require(plan['operation'] == 'community-update' and plan['eligibility'] is None
            and plan['recovery'] == 'coordinated-restore' and HEX.fullmatch(plan['edge_sha256'] or ''),
            'Exact coordinated platform transition required')
    return _authenticate_preservation_profile(permits, plan, composition_path, public_key, fingerprint)

def authenticate_extension_install_admission(permits, plan, composition_path, public_key, fingerprint, *, profile=None):
    """Bind an inactive extension addition to the existing signed preservation profile."""
    from community_update_plan import bound_plan, fields, inventory

    before, after, subject = plan['before'], plan['after'], plan['eligibility']
    inventory(before)
    inventory(after)
    fields(subject, {'sku', 'version', 'published_at', 'payload_sha256'},
           'Exact extension installation subject required')
    sku = subject['sku']
    require(type(sku) is str and sku not in before['extensions'] and sku in after['extensions'],
            'Exact new extension required')
    entry = after['extensions'][sku]
    require(entry['active'] is False and entry['version'] == subject['version']
            and entry['payload_sha256'] == subject['payload_sha256']
            and {key: value for key, value in after['extensions'].items() if key != sku} == before['extensions']
            and {key: value for key, value in after.items() if key != 'extensions'}
            == {key: value for key, value in before.items() if key != 'extensions'}
            and plan == bound_plan('extension-install', before, after, 'coordinated-restore', eligibility=subject),
            'Only a canonical inactive extension addition with coordinated recovery is supported')
    return _authenticate_preservation_profile(permits, plan, composition_path, public_key, fingerprint, profile=profile)


def _authenticate_preservation_profile(permits, plan, composition_path, public_key, fingerprint, *, profile=None):
    from community_compatibility import verify_record

    # Native Apply reads fixed custody. A paid transfer can verify its own
    # bounded staged subject before publishing the existing fixed files.
    profile = permits.private / 'preservation-admission.json' if profile is None else profile
    signature = profile.with_suffix('.json.sig')
    raw = private_bytes(profile)
    private_bytes(signature)
    record, signed_sha256 = verify_record(profile, signature, public_key, fingerprint)
    require(hashlib.sha256(raw).hexdigest() == signed_sha256, 'Signed preservation profile changed')
    installation, environment = permits.identity()
    composition = composition_record(composition_path)
    require(type(record) is dict and set(record) == {'schema', 'installation_id',
            'installation_environment_sha256', 'plan_sha256', 'composition_sha256',
            'private_mounts', 'processes'} and record['schema'] == 'aiblue.community.preservation-admission.v2'
            and record['installation_id'] == installation == plan['before']['installation_id']
            == plan['after']['installation_id']
            and record['installation_environment_sha256'] == environment
            and record['plan_sha256'] == plan['plan_sha256']
            and record['composition_sha256'] == hashlib.sha256(private_bytes(composition_path)).hexdigest()
            and composition['inventory'] == plan['before'],
            'Signed preservation profile differs from the installed platform and frozen plan')
    return signed_sha256


@dataclass(frozen=True)
class Admission:
    record_sha256: str
    composition_sha256: str
    context: dict
    services: dict
    targets: tuple
    processes: dict = field(default_factory=dict)


def admit(private, context, snapshot, runtime_services, call, *, expected_inventory, stopped=(), composition_path=None):
    """Read the fixed owner-only admission and verify every container and mount.

    Caller obtains context from ObservationPermits.context under the existing
    transaction lock. The installer must seal both fixed host records from its
    authenticated descriptors/profile. Their absence intentionally blocks an
    independent update. This function has no enrollment or legacy fallback.
    """
    private = Path(private)
    info = private.lstat()
    require(private.resolve() == private and stat.S_ISDIR(info.st_mode)
            and info.st_uid == os.geteuid() and not info.st_mode & 0o077,
            'Canonical owner-only private installation required')
    # private_bytes also verifies regular-file ownership, size and mode.
    raw = private_bytes(private / 'preservation-admission.json')
    try:
        record = json.loads(raw, object_pairs_hook=unique_fields)
        fields = {
            'schema', 'installation_id', 'installation_environment_sha256', 'plan_sha256',
            'composition_sha256', 'private_mounts'}
        if type(record) is dict and record.get('schema') == 'aiblue.community.preservation-admission.v2':
            fields.add('processes')
        require(type(record) is dict and set(record) == fields
                and record['schema'] in (SCHEMA, 'aiblue.community.preservation-admission.v2'),
            'Exact protected preservation admission required')
        require(context['phase'] == 'before' and context['purpose'] == 'community-installed-state'
                and record['installation_id'] == snapshot['installation_id'] == context['installation_id']
                and record['installation_environment_sha256'] == context['origin']['installation_environment_sha256']
                and record['plan_sha256'] == context['plan_sha256'] and HEX.fullmatch(record['plan_sha256']),
                'Preservation admission differs from current host authority')
        composition_path = private / 'composition.json' if composition_path is None else composition_path
        composition_raw = private_bytes(composition_path)
        composition = composition_record(composition_path)
        require(hashlib.sha256(composition_raw).hexdigest() == record['composition_sha256']
                and composition['inventory']['installation_id'] == record['installation_id']
                and composition['inventory'] == expected_inventory,
                'Preservation composition binding differs')
        services = tuple(runtime_services) + ('redis',)
        require('app' in runtime_services and len(set(services)) == len(services)
                and type(record['private_mounts']) is dict and set(record['private_mounts']) == set(services)
                and set(services) <= set(composition['services']) and set(stopped) <= set(services),
                'Complete private service cohort required')
        from community_docker_inventory import observation_compose
        environment = private / 'compose.env'
        environment_raw = private_bytes(environment)
        compose = observation_compose(composition, environment)
        seen = set()
        observed = {}
        processes = record.get('processes', {})
        if 'processes' in record:
            require(type(processes) is dict and set(processes) == set(runtime_services),
                    'Exact protected runtime process cohort required')
        # Enumerate the whole authenticated project, including stopped/orphan
        # containers. A targeted query alone can hide an unexpected writer.
        for service, image in sorted(composition['services'].items()):
            cid = call(compose + ['ps', '-a', '-q', service]).decode().strip()
            require(HEX.fullmatch(cid) and cid not in seen, 'Exact preservation container required')
            seen.add(cid)
            identity = json.loads(call(['docker', 'inspect', '--format', INSPECT, cid]),
                                  object_pairs_hook=unique_fields)
            require(identity == {'project': composition['project'], 'service': service, 'image': image,
                                 'running': service not in stopped, 'files': descriptor_files(composition, service)},
                    'Preservation container identity or writer state drift')
            if service in services:
                if service in processes:
                    process = processes[service]
                    require(type(process) is dict and set(process) == {'executable', 'argv', 'uid', 'gid', 'working_directory'}
                            and isinstance(process['executable'], str)
                            and (canonical(process['executable']) or process['executable'] == 'docker-php-entrypoint')
                            and type(process['argv']) is list and bool(process['argv'])
                            and all(isinstance(a, str) and len(a) <= 4096 and '\0' not in a for a in process['argv'])
                            and type(process['uid']) is int and process['uid'] > 0
                            and type(process['gid']) is int and process['gid'] > 0,
                            'Protected original runtime process required')
                    require(canonical(process['working_directory']), 'Original runtime working directory required')
                    live = json.loads(call(['docker', 'inspect', '--format', PROCESS, cid]),
                                      object_pairs_hook=unique_fields)
                    require(live == {'executable': process['executable'], 'argv': process['argv'],
                                     'user': str(process['uid']) + ':' + str(process['gid']),
                                     'working_directory': process['working_directory']},
                            'Original runtime process or numeric identity drift')
                mounts = normalize_mounts(call(['docker', 'inspect', '--format', MOUNTS, cid]))
                declared = record['private_mounts'][service]
                require(type(declared) is list and bool(declared), 'Private mount cohort required')
                for mount in declared:
                    require(type(mount) is dict and set(mount) == {'target', 'type', 'source', 'read_only'}
                            and private_target(mount['target']) and type(mount['read_only']) is bool
                            and mount['type'] in ('bind', 'volume', 'tmpfs')
                            and (mount['type'] != 'tmpfs' or mount['target'] == CONFIG_CACHE),
                            'Unapproved private preservation mount')
                require(len({m['target'] for m in declared}) == len(declared)
                        and all(m in mounts for m in declared), 'Admitted mount readback differs')
                # No unadmitted nested attachment may hide bytes in an otherwise
                # admitted private mount. Unrelated code/bridge mounts stay out.
                for m in mounts:
                    if any(PurePosixPath(d['target']) in PurePosixPath(m['target']).parents for d in declared):
                        require(m in declared, 'Unadmitted nested private attachment')
                if service == 'redis':
                    require(declared == [{'target': '/data', 'type': 'volume',
                                          'source': declared[0]['source'], 'read_only': False}],
                            'Exact persistent Redis volume required')
                else:
                    require(any(m['target'] == CONFIG_CACHE and m['type'] == 'tmpfs' for m in declared),
                            'Per-runtime configuration tmpfs required')
                for m in declared:
                    if m['type'] == 'volume':
                        value = json.loads(call(['docker', 'volume', 'inspect', '--format', VOLUME, m['source']]),
                                           object_pairs_hook=unique_fields)
                        require(value == {'name': m['source'], 'driver': 'local', 'options': None, 'scope': 'local'}
                                or value == {'name': m['source'], 'driver': 'local', 'options': {}, 'scope': 'local'},
                                'Unsupported private volume driver or backing options')
                observed[service] = {'container_id': cid, 'mounts': mounts, 'private_mounts': declared}
        all_ids = call(['docker', 'ps', '-a', '--no-trunc', '--quiet', '--filter',
                        'label=com.docker.compose.project=' + composition['project']]).decode().splitlines()
        require(len(all_ids) == len(set(all_ids)) and set(all_ids) == seen,
                'Unexpected preservation project containers')
        mapped = map_preservation_targets(snapshot, record['private_mounts']['app'], observed['app']['mounts'])
        # Check the descriptor and envelope bytes again after Docker I/O.
        require(private_bytes(private / 'preservation-admission.json') == raw
                and private_bytes(composition_path) == composition_raw
                and private_bytes(environment) == environment_raw,
                'Preservation admission changed during readback')
        composition_record(composition_path)
        return Admission(hashlib.sha256(raw).hexdigest(), record['composition_sha256'],
                         context.copy(), observed, tuple(mapped), processes)
    except (KeyError, TypeError, UnicodeError, json.JSONDecodeError):
        raise ValueError('Invalid preservation admission; private output withheld') from None


def capture_subjects(admission, *, durable=False):
    """Enumerate the entire admitted footprint, preserving each purpose binding.

    Shared persistent mounts have one physical subject. Runtime tmpfs is private
    to each container and must be captured before that container is stopped.
    Redis requires a separate stopped, durable checkpoint before its /data
    subject is captured. No subject is itself a proof of capture or recovery.
    """
    require(isinstance(admission, Admission), 'Authenticated preservation admission required')
    subjects = {}
    for service, state in sorted(admission.services.items()):
        for mount in state['private_mounts']:
            identity = {'type': mount['type'], 'source': mount['source']}
            if mount['type'] == 'tmpfs':
                identity.update(container_id=state['container_id'], target=mount['target'])
            digest = hashlib.sha256(json.dumps(identity, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
            if digest not in subjects:
                subjects[digest] = {'identity': identity, 'attachments': [], 'targets': []}
            subjects[digest]['attachments'].append({'service': service, **mount})
    for target in admission.targets:
        for subject in subjects.values():
            if {'service': 'app', **target['mount']} in subject['attachments']:
                subject['targets'].append({k: target[k] for k in ('container_path', 'kind', 'purpose', 'relative_path')})
                break
        else:
            raise ValueError('Preservation target has no capture subject')
    result = {'schema': 'aiblue.community.preservation-capture.v1',
              'admission_sha256': admission.record_sha256,
              'composition_sha256': admission.composition_sha256,
              'context': admission.context, 'subjects': subjects}
    if admission.processes:
        result.update(schema='aiblue.community.preservation-capture.v2', processes=admission.processes)
    if durable:
        result.update(schema='aiblue.community.preservation-capture.v3', original_observation={
            'record_sha256': admission.record_sha256, 'composition_sha256': admission.composition_sha256,
            'context': deepcopy(admission.context), 'services': deepcopy(admission.services),
            'targets': deepcopy(list(admission.targets)), 'processes': deepcopy(admission.processes)})
        # Reader limit is 1 MiB. Reserve an upper bound for each fixed-shape
        # archive receipt so a producer cannot create an unreadable checkpoint.
        require(len(subjects) <= 512
                and len(json.dumps(result, sort_keys=True).encode()) + len(subjects) * 512 + 128 <= 1048576,
                'Durable checkpoint metadata exceeds supported capacity')
    return result


def verify_archive_restore(archive, destination, *, maximum_bytes=1024 ** 3):
    """Restore into NEW private staging and verify bytes and archived metadata.

    Production mutation must separately revalidate admission and keep ingress
    closed. This helper never writes to an existing host mount, follows links,
    or treats successful archive parsing as a recovered installation.
    """
    archive, destination = Path(archive), Path(destination)
    require(archive.is_file() and not archive.is_symlink() and not destination.exists()
            and destination.parent.resolve() == destination.parent,
            'Exclusive archive restoration staging required')
    destination.mkdir(mode=0o700)
    metadata = {}
    total = 0
    try:
        with tarfile.open(archive, 'r:') as stream:
            for member in stream:
                name = member.name
                if name.startswith('./'):
                    name = name[2:]
                name = name.rstrip('/') if member.isdir() else name
                if name in ('', '.'):
                    require(member.isdir(), 'Invalid checkpoint archive root')
                    name = '.'
                else:
                    require(not name.startswith('/') and str(PurePosixPath(name)) == name
                            and '..' not in PurePosixPath(name).parts
                            and not any(ord(c) < 32 or ord(c) == 127 for c in name),
                            'Unsafe checkpoint archive path')
                require((member.isfile() or member.isdir()) and name not in metadata
                        and not member.sparse and 0 <= member.mode <= 0o777
                        and member.uid >= 0 and member.gid >= 0 and member.size >= 0
                        and isinstance(member.mtime, (int, float)) and math.isfinite(member.mtime)
                        and len(metadata) < 100000,
                        'Unsupported checkpoint archive entry')
                total += member.size
                require(total <= maximum_bytes, 'Checkpoint archive exceeds admitted capacity')
                target = destination / name
                require(all(p not in metadata or metadata[p]['kind'] == 'directory'
                            for p in (str(p) for p in PurePosixPath(name).parents)),
                        'Checkpoint archive parent is not a directory')
                entry = {'kind': 'directory' if member.isdir() else 'file', 'mode': member.mode,
                         'uid': member.uid, 'gid': member.gid, 'bytes': member.size,
                         'mtime_ns': int(member.mtime * 1000000000)}
                if member.isdir():
                    target.mkdir(mode=0o700, parents=True, exist_ok=True)
                else:
                    target.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
                    with stream.extractfile(member) as source, target.open('xb') as out:
                        shutil.copyfileobj(source, out)
                    require(target.stat().st_size == member.size, 'Checkpoint archive file is truncated')
                    entry['sha256'] = file_digest(target)
                metadata[name] = entry
        require(bool(metadata), 'Empty checkpoint archive')
        # Every nested directory created while streaming must itself be declared.
        actual = {str(p.relative_to(destination)) for p in destination.rglob('*')}
        require(actual == set(metadata) - {'.'}, 'Undeclared checkpoint archive directory')
        ownership_matches = True
        # Children first: restrictive directory modes must not block extraction.
        for name in sorted(metadata, key=lambda n: len(PurePosixPath(n).parts), reverse=True):
            target, entry = destination / name, metadata[name]
            observed = target.lstat()
            # Host staging may be unprivileged. Do not chown temporary files or
            # claim their numeric owner matches the eventual container restore.
            ownership_matches &= observed.st_uid == entry['uid'] and observed.st_gid == entry['gid']
            target.chmod(entry['mode'])
            os.utime(target, ns=(entry['mtime_ns'], entry['mtime_ns']), follow_symlinks=False)
            require(stat.S_IMODE(target.stat().st_mode) == entry['mode']
                    and target.stat().st_mtime_ns == entry['mtime_ns']
                    and (entry['kind'] == 'directory' or file_digest(target) == entry['sha256']),
                    'Checkpoint restoration differs')
        return {'archive_sha256': file_digest(archive), 'entry_count': len(metadata), 'bytes': total,
                'staging_ownership_matches': ownership_matches,
                'tree_sha256': hashlib.sha256(json.dumps(metadata, sort_keys=True, separators=(',', ':')).encode()).hexdigest()}
    except (tarfile.TarError, OSError, ValueError):
        # No exception includes names, tar text, data or host credentials.
        raise ValueError('Private checkpoint restoration failed; details withheld') from None


def file_digest(path):
    result = hashlib.sha256()
    with Path(path).open('rb') as stream:
        for block in iter(lambda: stream.read(1024 * 1024), b''):
            result.update(block)
    return result.hexdigest()


def write_restore_stream(archive, destination, expected, staging):
    """Frame validated bytes for the fixed receiver, with no paths on argv.

    expected is the receipt inside the authenticated encrypted checkpoint. Its
    manifest hash and installation binding must be checked by the coordinator.
    A framed stream grants no authority to start a recovery or select a root.
    """
    require(type(expected) is dict and set(expected) == {
        'archive_sha256', 'entry_count', 'bytes', 'staging_ownership_matches', 'tree_sha256'},
        'Exact captured archive receipt required')
    require(file_digest(archive) == expected['archive_sha256'], 'Captured subject bytes differ')
    observed = verify_archive_restore(archive, staging)
    require(all(observed[key] == expected[key] for key in expected if key != 'staging_ownership_matches'),
            'Captured subject metadata differs')
    entries = []
    with tarfile.open(archive, 'r:') as source:
        for member in source:
            path = member.name[2:] if member.name.startswith('./') else member.name
            path = path.rstrip('/') if member.isdir() else path
            path = '.' if path in ('', '.') else path
            value = {'path': path, 'kind': 'directory' if member.isdir() else 'file',
                     'mode': member.mode, 'uid': member.uid, 'gid': member.gid,
                     'mtime_ns': int(member.mtime * 1000000000), 'bytes': member.size}
            require(value['mtime_ns'] % 1000000000 == 0,
                    'Subsecond checkpoint timestamps require a supported restore transport')
            if member.isfile():
                digest = hashlib.sha256()
                with source.extractfile(member) as stream:
                    for block in iter(lambda: stream.read(1024 * 1024), b''):
                        digest.update(block)
                value['sha256'] = digest.hexdigest()
            entries.append((value, member.name))
        names = {v['path']: v for v, _ in entries}
        if set(names) == {'checkpoint'} and names['checkpoint']['kind'] == 'file':
            entries[0][0]['path'] = '.'
            kind = 'file'
        else:
            require(names.get('.', {}).get('kind') == 'directory', 'Explicit checkpoint directory root required')
            kind = 'directory'
        entries.sort(key=lambda pair: (pair[0]['path'].count('/'),
                                       '' if pair[0]['path'] == '.' else pair[0]['path']))
        header = {'schema': 'aiblue.community.restore-stream.v1', 'root_kind': kind,
                  'entries': [value for value, _ in entries]}
        raw = json.dumps(header, sort_keys=True, separators=(',', ':')).encode() + b'\n'
        require(len(raw) <= 4194304, 'Bounded checkpoint stream metadata required')
        fd = os.open(destination, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
        with os.fdopen(fd, 'wb') as output:
            output.write(raw)
            for value, name in entries:
                if value['kind'] == 'file':
                    with source.extractfile(name) as stream:
                        shutil.copyfileobj(stream, output)
            output.flush()
            os.fsync(output.fileno())
    require(file_digest(archive) == expected['archive_sha256'], 'Captured subject changed during framing')
    return {'stream_sha256': file_digest(destination), 'root_kind': kind,
            'entry_count': len(entries), 'bytes': expected['bytes']}


def capture_caches(admission, compose, capture, directory):
    """Capture EACH running PHP container's ephemeral config before SIGTERM."""
    directory = Path(directory)
    require(not directory.exists(), 'Configuration capture is single-use')
    directory.mkdir(mode=0o700)
    manifest = capture_subjects(admission, durable=True)
    captured = {}
    for key, subject in manifest['subjects'].items():
        if subject['identity']['type'] != 'tmpfs':
            continue
        attachment, = subject['attachments']
        path = directory / (key + '.tar')
        capture(compose + ['exec', '-T', '--user', '82:82', attachment['service'],
                           'tar', '-cf', '-', '-C', CONFIG_CACHE, '.'], path)
        require(path.stat().st_size <= 64 * 1024 ** 2, 'Configuration cache capture exceeds capacity')
        captured[key] = verify_archive_restore(path, directory / (key + '.restored'), maximum_bytes=16 * 1024 ** 2)
    require(len(captured) == sum(m['type'] == 'tmpfs' for s in admission.services.values()
                                for m in s['private_mounts']), 'Incomplete ephemeral configuration capture')
    from community_upgrade import write
    write(directory / 'manifest.json', {'capture': manifest, 'caches': captured})
    return manifest, captured
