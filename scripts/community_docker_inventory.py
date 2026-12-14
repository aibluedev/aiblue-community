"""Read back a protected Community composition from the actual Compose project."""

import hashlib
import json
import os
from pathlib import Path
import re
import stat

from community_compatibility import unique_fields
from community_update_plan import inventory, verify_observed, require


SCHEMA = 'aiblue.community.docker-composition.v1'
SCHEMA_V2 = 'aiblue.community.docker-composition.v2'
HEX = re.compile(r'[a-f0-9]{64}\Z')
IMAGE = re.compile(r'sha256:[a-f0-9]{64}\Z')
NAME = re.compile(r'[a-z0-9][a-z0-9_-]{0,95}\Z')
INSPECT = ('{"project":{{json (index .Config.Labels "com.docker.compose.project")}},'
           '"service":{{json (index .Config.Labels "com.docker.compose.service")}},'
           '"image":{{json .Image}},"running":{{json .State.Running}},'
           '"files":{{json (index .Config.Labels "com.docker.compose.project.config_files")}}}')


def composition_record(path):
    """Read bounded owner-only metadata; unsafe files never enter the planner."""
    with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb') as stream:
        info = os.fstat(stream.fileno())
        require(stat.S_ISREG(info.st_mode) and info.st_uid == os.geteuid()
                and not info.st_mode & 0o077 and 0 < info.st_size <= 262144,
                'Protected composition inventory required')
        raw = stream.read(262145)
        require(len(raw) == info.st_size, 'Composition inventory changed during read')
    record = json.loads(raw, object_pairs_hook=unique_fields)
    expected = {'schema', 'inventory', 'project', 'services', 'descriptors'}
    if type(record) is dict and record.get('schema') == SCHEMA_V2:
        expected.update(('service_descriptors', 'active_descriptors'))
    require(type(record) is dict and set(record) == expected
            and record['schema'] in (SCHEMA, SCHEMA_V2) and isinstance(record['project'], str)
            and NAME.fullmatch(record['project']),
            'Unknown composition inventory schema or scope')
    inventory(record['inventory'])
    require(type(record['services']) is dict and {'app', 'web'} <= set(record['services'])
            and all(NAME.fullmatch(name) and isinstance(image, str) and IMAGE.fullmatch(image)
                    for name, image in record['services'].items()),
            'Exact runtime service identities required')
    require(type(record['descriptors']) is list and bool(record['descriptors']),
            'Exact Compose descriptors required')
    seen = set()
    for item in record['descriptors']:
        require(type(item) is dict and set(item) == {'path', 'sha256'}
                and isinstance(item['path'], str) and isinstance(item['sha256'], str)
                and HEX.fullmatch(item['sha256']),
                'Invalid Compose descriptor identity')
        descriptor = Path(item['path'])
        require(descriptor.is_absolute() and descriptor.resolve() == descriptor and descriptor not in seen
                and ',' not in item['path'],
                'Canonical Compose descriptor required')
        with os.fdopen(os.open(descriptor, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb') as stream:
            info = os.fstat(stream.fileno())
            require(stat.S_ISREG(info.st_mode) and 0 < info.st_size <= 1024 * 1024,
                    'Regular Compose descriptor required')
            raw = stream.read(1024 * 1024 + 1)
            require(len(raw) == info.st_size and hashlib.sha256(raw).hexdigest() == item['sha256'],
                    'Compose descriptor bytes differ')
        seen.add(descriptor)
    if record['schema'] == SCHEMA_V2:
        chains = record['service_descriptors']
        declared = [v['path'] for v in record['descriptors']]
        active = record['active_descriptors']
        require(type(active) is list and bool(active) and all(isinstance(p, str) for p in active)
                and len(active) == len(set(active)) and set(active) <= set(declared),
                'Exact active descriptor chain required')
        require(type(chains) is dict and set(chains) == set(record['services']),
                'Complete per-service descriptor chains required')
        for chain in chains.values():
            require(type(chain) is list and bool(chain) and all(isinstance(p, str) for p in chain)
                    and len(chain) == len(set(chain)) and set(chain) <= set(declared),
                    'Unadmitted per-service descriptor chain')
    return record


def descriptor_files(record, service):
    return ','.join(record['service_descriptors'][service] if record['schema'] == SCHEMA_V2
                    else [item['path'] for item in record['descriptors']])


def active_paths(record):
    return record['active_descriptors'] if record['schema'] == SCHEMA_V2 else [v['path'] for v in record['descriptors']]


def observation_compose(record, env_file=None):
    args = ['docker', 'compose']
    if env_file is not None:
        path = Path(env_file)
        require(path.is_absolute() and path.resolve() == path, 'Canonical Compose environment required')
        args.extend(['--env-file', str(path)])
    args.extend(['-p', record['project']])
    for path in active_paths(record):
        args.extend(['-f', path])
    return args


def capture_clean_composition(compose, expected_services, descriptor_chains, descriptors, state, call):
    """Collect a proposed empty composition from an authenticated clean install.

    The caller still has to verify the signed images and read the live app
    inventory before publishing this record. No caller-supplied container IDs.
    """
    project = compose[compose.index('-p') + 1]
    active = [compose[position + 1] for position, option in enumerate(compose) if option == '-f']
    images, per_service = {}, {}
    for service in sorted(expected_services):
        cid = call(compose + ['ps', '-a', '-q', service]).decode().strip()
        require(HEX.fullmatch(cid), 'Exact clean runtime container required')
        item = json.loads(call(['docker', 'inspect', '--format', INSPECT, cid]), object_pairs_hook=unique_fields)
        require(type(item) is dict and set(item) == {'project', 'service', 'image', 'running', 'files'}
                and item['project'] == project and item['service'] == service and item['running'] is True
                and isinstance(item['image'], str) and IMAGE.fullmatch(item['image'])
                and isinstance(item['files'], str), 'Clean runtime identity or state differs')
        chain = item['files'].split(',')
        require(chain in descriptor_chains[service], 'Clean runtime used an unapproved descriptor chain')
        images[service] = item['image']
        per_service[service] = chain
    return {'schema': SCHEMA_V2, 'project': project, 'inventory': state, 'services': images,
            'descriptors': [{'path': path, 'sha256': digest} for path, digest in descriptors.items()],
            'service_descriptors': per_service, 'active_descriptors': active}


def verify_docker_composition(record_path, call, *, project, services, stopped=(), env_file=None):
    """Verify only Docker metadata; never manufacture an application observation.

    The adapter must first authenticate the package and composition inputs.
    Project and services come from the authenticated host topology.
    Stopped services are explicitly expected only at the quiescent boundary.
    """
    record = composition_record(record_path)
    require(record['project'] == project and set(record['services']) == set(services),
            'Composition scope differs from authenticated host topology')
    require(set(stopped) <= set(services), 'Unexpected stopped service scopes')
    compose = observation_compose(record, env_file)
    ids = set()
    containers = {}
    for name, expected in sorted(record['services'].items()):
        cid = call(compose + ['ps', '-a', '-q', name]).decode().strip()
        require(HEX.fullmatch(cid) and cid not in ids, f'Unexpected container count for {name}')
        ids.add(cid)
        result = json.loads(call(['docker', 'inspect', '--format', INSPECT, cid]), object_pairs_hook=unique_fields)
        require(result == {'project': record['project'], 'service': name, 'image': expected,
                           'running': name not in stopped, 'files': descriptor_files(record, name)},
                f'Runtime identity, state or descriptor drift for {name}')
        containers[name] = cid
    # Compose service queries omit orphan services and one-off containers.
    # Enumerate by the project label directly, including stopped containers.
    observed_ids = call(['docker', 'ps', '-a', '--no-trunc', '--quiet', '--filter',
                         'label=com.docker.compose.project=' + project]).decode().splitlines()
    require(all(HEX.fullmatch(cid) for cid in observed_ids)
            and len(observed_ids) == len(set(observed_ids)) and set(observed_ids) == ids,
            'Unexpected containers in authenticated Compose project')
    return record, containers


def observe_docker_inventory(record_path, call, application_inventory, *, project, services, stopped=(), env_file=None):
    """Join verified Docker metadata to a separately observed application state."""
    record, _ = verify_docker_composition(record_path, call, project=project,
                                         services=services, stopped=stopped, env_file=env_file)
    live = application_inventory()
    verify_observed(record['inventory'], live)
    return live
