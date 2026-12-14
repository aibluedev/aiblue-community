"""Materialize and inspect authenticated packages for the shared Docker runtime.

The caller verifies signed packages and the plan before entering this module.
The host transaction owns descriptor switching and restores its prior descriptor
and data checkpoint. This module never switches a running installation.
"""
import hashlib
import json
import os
import re
from pathlib import Path, PurePosixPath
import stat

from community_extension_payload import sha, stage_composition
from community_update_plan import inventory, require, verify_observed


MOUNT = '/opt/aiblue/official-packages'
PHP_SERVICES = {'app', 'worker', 'documents-worker', 'voice-worker', 'transcription-worker',
                'websites-worker', 'heartbeat-worker', 'scheduler'}


def verify_package_files(root, packages):
    """Read actual deployed bytes, including inactive packages, without executing PHP."""
    root = Path(root)
    require(root.is_absolute() and root.resolve() == root and root.is_dir(),
            'Canonical package composition required')
    expected_files = {}
    expected_directories = {root}
    for sku, package in packages.items():
        for name, subject in package.files.items():
            path = root / sku / name
            require(root in path.parents and '..' not in path.parts,
                    'Package file escaped composition')
            expected_files[path] = subject
            expected_directories.update(path.parents)
    observed_files = set()
    observed_directories = {root}
    for parent, directories, files in os.walk(root, followlinks=False):
        for name in directories:
            path = Path(parent) / name
            require(not path.is_symlink(), 'Package directory symlink refused')
            observed_directories.add(path)
        for name in files:
            path = Path(parent) / name
            require(path in expected_files, 'Unexpected deployed package file')
            with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb') as stream:
                info = os.fstat(stream.fileno())
                require(stat.S_ISREG(info.st_mode) and info.st_size == expected_files[path].bytes
                        and sha(stream) == expected_files[path], 'Deployed package bytes differ')
            observed_files.add(path)
    require(observed_files == set(expected_files)
            and observed_directories == {p for p in expected_directories if p == root or root in p.parents},
            'Deployed package file or directory inventory differs')


def materialize(plan, packages, parent, runtime_services):
    """Create a read-only mount and deterministic registration data for app/workers.

    runtime_services comes from the authenticated descriptor, excluding isolated
    processors and services that do not run PHP. The returned overlay is staged
    input for the existing coordinator, with the canonical images untouched.
    """
    require(type(runtime_services) is tuple and bool(runtime_services)
            and 'app' in runtime_services and len(set(runtime_services)) == len(runtime_services)
            and set(runtime_services) <= PHP_SERVICES,
            'Exact authenticated PHP runtime service cohort required')
    inventory(plan['after'])
    entries = plan['after']['extensions']
    root, registrations = stage_composition(entries, packages, parent)
    verify_package_files(root, packages)
    autoload = {}
    files = {}
    for sku, package in sorted(packages.items()):
        autoload.update({name: f'{sku}/{path}'
                         for name, path in {**package.autoload, **package.registrations}.items()})
        files.update({f'{sku}/{name}': {'bytes': pin.bytes, 'sha256': pin.sha256}
                      for name, pin in package.files.items()})
    registry = {'schema': 'aiblue.community.package-registrations.v2',
                'plan_sha256': plan['plan_sha256'], 'extensions': entries,
                'registrations': registrations, 'autoload': autoload, 'files': files}
    raw = json.dumps(registry, sort_keys=True, separators=(',', ':')).encode()
    # Keep metadata separate from the payload tree, so exact subject enumeration
    # remains possible even when a package contains a file named registry.json.
    record = root.with_suffix('.registry.json')
    with record.open('xb') as stream:
        stream.write(raw)
        stream.flush()
        os.fsync(stream.fileno())
    record.chmod(0o444)
    for parent_path, directories, files in os.walk(root):
        for name in files:
            (Path(parent_path) / name).chmod(0o444)
        for name in directories:
            (Path(parent_path) / name).chmod(0o555)
    root.chmod(0o555)
    digest = hashlib.sha256(raw).hexdigest()
    services = {}
    for service in runtime_services:
        services[service] = {
            'volumes': [
                {'type': 'bind', 'source': str(root), 'target': MOUNT, 'read_only': True,
                 'bind': {'create_host_path': False}},
                {'type': 'bind', 'source': str(record), 'target': MOUNT + '.registry.json',
                 'read_only': True, 'bind': {'create_host_path': False}},
            ],
            'environment': {'AIBLUE_PACKAGE_REGISTRY': MOUNT + '.registry.json',
                            'AIBLUE_PACKAGE_REGISTRY_SHA256': digest},
        }
    return root, record, {'services': services}


def observe_inventory(expected, root, packages, application_state, platform_state):
    """Join live module state to inspected package bytes and authenticated subjects.

    application_state must supply installation_id, core_packages, and extensions
    from the running application. Each extension supplies version, active,
    revision, configuration_sha256 and rights_sha256. It cannot inject package
    identities. Missing providers or snapshots fail visibly.
    """
    inventory(expected)
    require(set(packages) == set(expected['extensions']), 'Package cohort differs from inventory')
    if root is None:
        require(not packages, 'An unmounted runtime cannot have independent packages')
    else:
        verify_package_files(root, packages)
    snapshot = validate_application_state(application_state())
    live = {key: snapshot[key] for key in ('installation_id', 'core_packages', 'extensions')}
    require(type(live) is dict and set(live) == {'installation_id', 'core_packages', 'extensions'}
            and type(live['extensions']) is dict and set(live['extensions']) == set(packages),
            'Live application composition required')
    extensions = {}
    for sku, package in packages.items():
        state = live['extensions'][sku]
        require(type(state) is dict and set(state) == {
            'version', 'active', 'revision', 'configuration_sha256', 'rights_sha256'},
            'Exact live extension state required')
        extensions[sku] = {**state, 'manifest_sha256': package.manifest_sha256,
                           'payload_sha256': package.payload.sha256}
    platform = platform_state()
    require(type(platform) is dict and set(platform) == {
        'source_sha', 'package_sha256', 'platform', 'platform_contract'},
        'Observed platform identity required')
    observed = {'schema': expected['schema'], **platform, 'installation_id': live['installation_id'],
                'core_packages': live['core_packages'], 'extensions': extensions}
    verify_observed(expected, observed)
    return observed


MOUNT_INSPECT = (
    '{{range .Mounts}}'
    '{{if or (eq .Destination "' + MOUNT + '") (eq .Destination "' + MOUNT + '.registry.json")}}'
    '{"source":{{json .Source}},"target":{{json .Destination}},'
    '"type":{{json .Type}},"writable":{{json .RW}}}{{println}}'
    '{{end}}{{end}}'
)
MOUNT_TARGETS_INSPECT = '{{range .Mounts}}{{json .Destination}}{{println}}{{end}}'


def verify_runtime_mounts(call, compose, root, record, runtime_services):
    """Verify the package mounts or their absence; never request container secrets."""
    require(set(runtime_services) <= PHP_SERVICES and 'app' in runtime_services,
            'Exact authenticated PHP runtime service cohort required')
    require((root is None) == (record is None), 'Exact package mount pair required')
    unmounted = root is None
    expected = [
        {'source': str(root), 'target': MOUNT, 'type': 'bind', 'writable': False},
        {'source': str(record), 'target': MOUNT + '.registry.json', 'type': 'bind', 'writable': False},
    ]
    for service in runtime_services:
        container = call(compose + ['ps', '-a', '-q', service]).decode().strip()
        require(len(container) == 64 and all(c in '0123456789abcdef' for c in container),
                'Exact runtime container required for mount readback')
        template = MOUNT_TARGETS_INSPECT if unmounted else MOUNT_INSPECT
        raw = call(['docker', 'inspect', '--format', template, container])
        require(len(raw) <= 16384, 'Bounded runtime mount readback required')
        mounts = [json.loads(line) for line in raw.splitlines() if line.strip()]
        if unmounted:
            for target in mounts:
                require(isinstance(target, str) and target.startswith('/')
                        and str(PurePosixPath(target)) == target and not target.startswith('//')
                        and '..' not in PurePosixPath(target).parts, 'Invalid runtime mount destination')
                path = PurePosixPath(target)
                for package_path in (PurePosixPath(MOUNT), PurePosixPath(MOUNT + '.registry.json')):
                    require(path != package_path and path not in package_path.parents
                            and package_path not in path.parents, 'Runtime package mount drift')
            continue
        require(len(mounts) == 2 and sorted(mounts, key=lambda m: m['target']) == expected,
                'Runtime package mount drift')


def validate_application_state(value):
    """Validate DTO version and target syntax, never authorize a filesystem path."""
    base = {'installation_id', 'core_packages', 'extensions'}
    require(type(value) is dict, 'Exact live application inventory required')
    if set(value) == base:
        return value  # Legacy observation alone cannot establish recovery coverage.
    require(set(value) == base | {'schema', 'preservation_targets'}
            and value['schema'] == 'aiblue.community-installed-state.v2'
            and type(value['preservation_targets']) is list,
            'Exact live application inventory required')
    seen = set()
    kinds = {}
    for target in value['preservation_targets']:
        require(type(target) is dict and set(target) == {'container_path', 'kind', 'purpose'}
                and isinstance(target['container_path'], str)
                and target['kind'] in ('file', 'directory')
                and target['purpose'] in ('module-rights', 'application-config-cache', 'private-core-state'),
                'Invalid preservation target shape')
        path = target['container_path']
        normalized = PurePosixPath(path)
        require(path.startswith('/') and not path.startswith('//') and str(normalized) == path
                and '..' not in normalized.parts and path != '/'
                and not any(ord(char) < 32 or ord(char) == 127 for char in path)
                and (path, target['kind'], target['purpose']) not in seen
                and kinds.get(path, target['kind']) == target['kind'],
                'Noncanonical, conflicting or duplicate preservation target')
        seen.add((path, target['kind'], target['purpose']))
        kinds[path] = target['kind']
    return value


def read_application_state(call, compose, permit, *, credential_path=None):
    """Invoke the fixed runtime-owned snapshot command through the existing host.

    The command's producer owns tenant/scope completeness and the digest of
    configuration and rights. Errors propagate through the host's sanitized
    command boundary. No migration authority is used by this invocation.
    """
    from community_compatibility import unique_fields

    require(type(permit) is dict and set(permit) == {'schema', 'capability', 'authorization'}
            and permit['schema'] == 'aiblue.community.installed-state-request.v1',
            'Host-issued observation request required')
    request = permit
    if credential_path is not None and (credential_path.exists() or credential_path.is_symlink()):
        from community_observation import private_bytes
        credential = private_bytes(credential_path)
        require(re.fullmatch(rb'[a-f0-9]{64}\n?', credential), 'Invalid private observer credential')
        request = {**permit, 'schema': 'aiblue.community.installed-state-request.v2',
                   'database_password': credential.rstrip(b'\n').decode('ascii')}
    body = json.dumps(request, sort_keys=True, separators=(',', ':')).encode() + b'\n'
    require(len(body) <= 8192, 'Bounded host observation request required')
    raw = call(compose + ['exec', '-T', '--user', '82:82', '-w', '/var/www/html',
                          'app', 'php', 'artisan', 'community:installed-state', '--no-interaction'], data=body)
    require(isinstance(raw, bytes) and 0 < len(raw) <= 262144,
            'Bounded live application inventory required')
    try:
        value = json.loads(raw, object_pairs_hook=unique_fields)
    except (ValueError, TypeError, UnicodeError):
        raise ValueError('Invalid live application inventory') from None
    return validate_application_state(value)


def runtime_descriptor(parent, registry, overlay, images, plan, *, side='after'):
    """Validate an entire image/package binding before any descriptor write."""
    from community_compatibility import bounded, unique_fields

    parent, registry = Path(parent), Path(registry)
    require(type(images) is dict and 'app' in images
            and all(isinstance(name, str) and re.fullmatch(r'[a-z0-9][a-z0-9_-]{0,95}', name)
                    and isinstance(image, str) and re.fullmatch(r'sha256:[a-f0-9]{64}', image)
                    for name, image in images.items()), 'Exact authenticated service image identities required')
    info = parent.lstat()
    require(parent.resolve() == parent and stat.S_ISDIR(info.st_mode)
            and info.st_uid == os.geteuid() and not info.st_mode & 0o077,
            'Private runtime descriptor workspace required')
    require(registry.parent == parent and registry.resolve() == registry,
            'Registry outside runtime descriptor workspace')
    raw = bounded(registry)
    state = json.loads(raw, object_pairs_hook=unique_fields)
    require(side in ('before', 'after') and state.get('schema') == 'aiblue.community.package-registrations.v2'
            and state.get('plan_sha256') == plan['plan_sha256']
            and state.get('extensions') == plan[side]['extensions'],
            'Runtime registry differs from authenticated plan')
    require(type(overlay) is dict and set(overlay) == {'services'}
            and type(overlay['services']) is dict and 'app' in overlay['services']
            and set(overlay['services']) <= PHP_SERVICES & set(images),
            'Invalid runtime overlay service cohort')
    first = overlay['services']['app']
    require(type(first) is dict and type(first.get('volumes')) is list and len(first['volumes']) == 2,
            'Exact runtime overlay mounts required')
    root = Path(first['volumes'][0]['source'])
    require(root.parent == parent and root.resolve() == root and root.is_dir()
            and registry == root.with_suffix('.registry.json'), 'Unbound runtime package root')
    expected = {
        'volumes': [
            {'type': 'bind', 'source': str(root), 'target': MOUNT, 'read_only': True,
             'bind': {'create_host_path': False}},
            {'type': 'bind', 'source': str(registry), 'target': MOUNT + '.registry.json',
             'read_only': True, 'bind': {'create_host_path': False}},
        ],
        'environment': {'AIBLUE_PACKAGE_REGISTRY': MOUNT + '.registry.json',
                        'AIBLUE_PACKAGE_REGISTRY_SHA256': hashlib.sha256(raw).hexdigest()},
    }
    require(all(value == expected for value in overlay['services'].values()),
            'Runtime overlay differs from verified mounts and registry')
    result = {'services': {name: {'image': image} for name, image in images.items()}}
    for name in overlay['services']:
        result['services'][name].update(expected)
    return result


def bind_runtime_descriptor(descriptor, registry, overlay, images, plan, *, previous_digest=None):
    """Atomically bind mounts and exact signed image IDs in the existing override."""
    from community_compatibility import bounded, unique_fields
    from community_upgrade import write

    descriptor = Path(descriptor)
    result = runtime_descriptor(descriptor.parent, registry, overlay, images, plan)
    require(not descriptor.is_symlink(), 'Runtime descriptor symlink refused')
    previous = bounded(descriptor) if descriptor.exists() else None
    if previous_digest is not None:
        require(previous is not None and hashlib.sha256(previous).hexdigest() == previous_digest,
                'Runtime descriptor changed before verified image normalization')
    elif previous is not None:
        existing = json.loads(previous, object_pairs_hook=unique_fields)
        require(type(existing) is dict and set(existing) == {'services'}
                and type(existing['services']) is dict and set(existing['services']) <= set(images)
                and all(value == {'image': images[name]} for name, value in existing['services'].items()),
                'Staged image descriptor differs from authenticated target')
    write(descriptor, result)
    return hashlib.sha256(descriptor.read_bytes()).hexdigest()


CONFIG_CACHE = '/var/www/html/bootstrap/cache'


def map_preservation_targets(snapshot, private_mounts, observed_mounts):
    """Map DTO targets onto host-admitted private mounts and actual readback.

    private_mounts comes from the host's authenticated descriptor/profile, never
    from PHP or a request. Both inputs use normalized mount identities with
    target/type/source/read_only; named-volume source is its verified volume
    identity, bind source is its admitted canonical host path. observed_mounts
    includes all app mounts so a nested, unapproved attachment cannot be hidden.
    This verifies coverage identities; it does not prove capture or restoration.
    """
    validate_application_state(snapshot)
    require(snapshot.get('schema') == 'aiblue.community-installed-state.v2',
            'Versioned preservation footprint required')
    declared = {}
    actual = {}
    for values, output in ((private_mounts, declared), (observed_mounts, actual)):
        require(type(values) is list, 'Host mount inventory required')
        for mount in values:
            require(type(mount) is dict and set(mount) == {'target', 'type', 'source', 'read_only'}
                    and isinstance(mount['target'], str) and isinstance(mount['source'], str)
                    and mount['type'] in ('bind', 'volume', 'tmpfs') and type(mount['read_only']) is bool,
                    'Exact mount identity required')
            target = mount['target']
            require(target.startswith('/') and str(PurePosixPath(target)) == target
                    and '..' not in PurePosixPath(target).parts and target != '/'
                    and not target.startswith('//') and target not in output
                    and not any(ord(c) < 32 or ord(c) == 127 for c in target),
                    'Canonical unique mount target required')
            source = mount['source']
            if mount['type'] == 'bind':
                require(source.startswith('/') and not source.startswith('//')
                        and str(PurePosixPath(source)) == source and '..' not in PurePosixPath(source).parts
                        and not any(ord(c) < 32 or ord(c) == 127 for c in source),
                        'Canonical admitted bind source required')
            elif mount['type'] == 'tmpfs':
                require(source == '', 'Tmpfs cannot identify a host source')
            else:
                require(re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]*', source), 'Exact admitted volume identity required')
            output[target] = mount
    mapped = []
    for target in snapshot['preservation_targets']:
        path = PurePosixPath(target['container_path'])
        require(not (path == PurePosixPath('/var/www/html/public')
                     or PurePosixPath('/var/www/html/public') in path.parents)
                and not (path == PurePosixPath('/run/aiblue-updates')
                         or PurePosixPath('/run/aiblue-updates') in path.parents),
                'Preservation target outside private state boundary')
        parents = [key for key in actual if path == PurePosixPath(key) or PurePosixPath(key) in path.parents]
        require(bool(parents), 'Preservation target is not mounted state')
        selected = max(parents, key=lambda key: len(PurePosixPath(key).parts))
        require(selected in declared and declared[selected] == actual[selected],
                'Preservation mount is unadmitted or drifted')
        mount = actual[selected]
        if mount['type'] == 'tmpfs':
            require(selected == CONFIG_CACHE and target['purpose'] == 'application-config-cache',
                    'Preservation target on unsupported ephemeral storage')
        else:
            require(target['purpose'] in ('module-rights', 'private-core-state'),
                    'Configuration cache requires its fixed tmpfs')
        if target['kind'] == 'directory':
            for nested, observed in actual.items():
                if path in PurePosixPath(nested).parents:
                    require(nested in declared and declared[nested] == observed,
                            'Unadmitted nested preservation mount')
        mapped.append({**target, 'mount': mount.copy(),
                       'relative_path': str(path.relative_to(PurePosixPath(selected)))})
    return mapped
