"""Read-only planning for independently released Community and extension subjects.

The host supplies package metadata projected from authenticated manifests, and
an inventory measured from the installed composition. A plan binds these
inputs to the transaction. Signature, actor, entitlement and recovery checks
remain mandatory at the host boundary.
"""

import hashlib
import json
import re
from uuid import UUID

from community_compatibility import verify_record
import provenance


INVENTORY = 'aiblue.community.inventory.v1'
EDGE = 'aiblue.community.compatibility.v2'
PLAN = 'aiblue.community.update-plan.v1'
PLATFORM = {'source_sha', 'package_sha256', 'platform', 'platform_contract'}
EXTENSION = {'version', 'manifest_sha256', 'payload_sha256', 'active', 'revision',
             'configuration_sha256', 'rights_sha256'}
MANIFEST = {'sku', 'version', 'published_at', 'payload_sha256', 'platform',
            'platform_contracts', 'requires_extensions', 'requires_core', 'conflicts'}
IDENTIFIER = re.compile(r'[a-z0-9][a-z0-9._-]{0,95}\Z')
SKU = re.compile(r'(?=.{1,96}\Z)[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+\Z')
CORE_ID = re.compile(r'[a-zA-Z0-9][a-zA-Z0-9._@+-]{0,127}\Z')
VERSION = re.compile(r'(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\Z')
RECOVERY = {'verified-schema-compatible', 'coordinated-restore'}


def require(condition, message):
    if not condition:
        raise ValueError(message)


def matches(value, pattern):
    return type(value) is str and pattern.fullmatch(value) is not None


def fields(record, expected, message):
    require(type(record) is dict and set(record) == expected, message)


def uuid(value):
    try:
        return type(value) is str and len(value) == 36 and str(UUID(value)) == value
    except ValueError:
        return False


def unique_list(values, pattern):
    return (type(values) is list and len(values) <= 256
            and all(matches(value, pattern) for value in values)
            and len(set(values)) == len(values))


def platform(record):
    require(matches(record['source_sha'], provenance.SHA)
            and matches(record['package_sha256'], provenance.DIGEST)
            and record['platform'] == 'linux/amd64'
            and matches(record['platform_contract'], IDENTIFIER), 'Invalid Community platform identity')
    return {key: record[key] for key in PLATFORM}


def inventory(record):
    fields(record, PLATFORM | {'schema', 'installation_id', 'core_packages', 'extensions'},
           'Exact installed composition required')
    require(record['schema'] == INVENTORY and uuid(record['installation_id']), 'Invalid installation identity')
    platform(record)
    require(type(record['core_packages']) is dict and len(record['core_packages']) <= 256
            and all(matches(key, CORE_ID) and matches(digest, provenance.DIGEST)
                    for key, digest in record['core_packages'].items()), 'Invalid installed Core inventory')
    require(type(record['extensions']) is dict and len(record['extensions']) <= 256,
            'Invalid installed extension inventory')
    for sku, entry in record['extensions'].items():
        require(matches(sku, SKU), 'Invalid extension identity')
        fields(entry, EXTENSION, f'Invalid installed record for {sku}')
        require(matches(entry['version'], VERSION) and type(entry['active']) is bool and uuid(entry['revision'])
                and all(matches(entry[key], provenance.DIGEST) for key in
                        ('manifest_sha256', 'payload_sha256', 'configuration_sha256', 'rights_sha256')),
                f'Invalid installed subjects for {sku}')


def dependency_contract(requirements, key_pattern, value_pattern):
    return (type(requirements) is dict and len(requirements) <= 256
            and all(matches(key, key_pattern) and bool(values) and unique_list(values, value_pattern)
                    for key, values in requirements.items()))


def extension_contracts(state, manifests):
    require(type(manifests) is dict, 'Authenticated extension manifests required')
    extensions = state['extensions']
    for sku in sorted(extensions):
        entry = extensions[sku]
        manifest = manifests.get(entry['manifest_sha256'])
        fields(manifest, MANIFEST, f'Authenticated package metadata unavailable for {sku}')
        require((manifest['sku'], manifest['version'], manifest['payload_sha256'], manifest['platform'])
                == (sku, entry['version'], entry['payload_sha256'], state['platform'])
                and type(manifest['published_at']) is int and manifest['published_at'] > 0,
                f'Signed package identity differs for {sku}')
        require(unique_list(manifest['platform_contracts'], IDENTIFIER)
                and state['platform_contract'] in manifest['platform_contracts'],
                f'Incompatible extension {sku} on {state["platform_contract"]}')
        require(dependency_contract(manifest['requires_extensions'], SKU, VERSION)
                and dependency_contract(manifest['requires_core'], CORE_ID, provenance.DIGEST)
                and unique_list(manifest['conflicts'], SKU), f'Invalid dependency contract for {sku}')
        for dependency, versions in manifest['requires_extensions'].items():
            require(dependency != sku and extensions.get(dependency, {}).get('version') in versions,
                    f'Incompatible extension {sku} requires {dependency}')
        for dependency, digests in manifest['requires_core'].items():
            require(state['core_packages'].get(dependency) in digests,
                    f'Incompatible extension {sku} requires Core package {dependency}')
        for conflict in manifest['conflicts']:
            require(conflict not in extensions, f'Incompatible extension {sku} conflicts with {conflict}')


def bound_plan(operation, before, after, recovery, eligibility=None, edge_sha256=None):
    plan = {'schema': PLAN, 'operation': operation, 'before': before, 'after': after,
            'recovery': recovery, 'eligibility': eligibility, 'edge_sha256': edge_sha256}
    canonical = json.dumps(plan, sort_keys=True, separators=(',', ':')).encode()
    return {**json.loads(canonical), 'plan_sha256': hashlib.sha256(canonical).hexdigest()}


def community_plan(edge, installed, target, manifests, *, edge_sha256):
    """Validate an authenticated v2 platform edge with no extension publications."""
    inventory(installed)
    fields(target, PLATFORM, 'Exact canonical target platform required')
    current, candidate = platform(installed), platform(target)
    fields(edge, {'schema', 'from', 'to', 'core_packages', 'recovery'}, 'Exact signed platform edge required')
    require(edge['schema'] == EDGE and matches(edge_sha256, provenance.DIGEST)
            and edge['from'] == current and edge['to'] == candidate
            and current['source_sha'] != candidate['source_sha']
            and current['package_sha256'] != candidate['package_sha256'], 'Unsupported signed Community edge')
    require(type(edge['recovery']) is str and edge['recovery'] in RECOVERY, 'Explicit recovery required')
    require(dependency_contract(edge['core_packages'], CORE_ID, provenance.DIGEST),
            'Invalid platform Core compatibility')
    for key, digest in installed['core_packages'].items():
        require(digest in edge['core_packages'].get(key, []), f'Incompatible installed Core package {key}')
    extension_contracts(installed, manifests)
    after = {**installed, **candidate}
    extension_contracts(after, manifests)
    return bound_plan('community-update', installed, after, edge['recovery'], edge_sha256=edge_sha256)


def verify_community_plan(record, signature, public_key, fingerprint, installed, target, manifests):
    edge, digest = verify_record(record, signature, public_key, fingerprint)
    return community_plan(edge, installed, target, manifests, edge_sha256=digest)


def extension_successor(operation, sku, installed, target, manifests):
    """One selected subject; callers validate the complete final composition."""
    before, after = installed['extensions'], target['extensions']
    successor = after[sku]
    publication = manifests[successor['manifest_sha256']]
    if operation == 'extension-install':
        require(sku not in before and not successor['active'], 'New extension must register inactive')
    else:
        require(sku in before, 'Extension update needs an installed predecessor')
        previous = before[sku]
        require(all(previous[key] == successor[key] for key in ('active', 'configuration_sha256', 'rights_sha256')),
                'Extension update cannot change activation, configuration or rights')
        require(previous['revision'] != successor['revision']
                and previous['manifest_sha256'] != successor['manifest_sha256']
                and tuple(map(int, successor['version'].split('.'))) > tuple(map(int, previous['version'].split('.')))
                and publication['published_at'] >= manifests[previous['manifest_sha256']]['published_at'],
                'Extension update requires a new signed version and subject')
    return {key: publication[key] for key in ('sku', 'version', 'published_at', 'payload_sha256')}


def extension_plan(operation, sku, installed, target, manifests):
    """Validate an independently authenticated target package without changing the platform."""
    require(operation in ('extension-install', 'extension-update') and matches(sku, SKU),
            'Unsupported extension operation')
    inventory(installed)
    inventory(target)
    require({key: value for key, value in installed.items() if key != 'extensions'}
            == {key: value for key, value in target.items() if key != 'extensions'},
            'Extension operation cannot change the platform, installation or Core')
    before, after = installed['extensions'], target['extensions']
    require(sku in after and {key: value for key, value in before.items() if key != sku}
            == {key: value for key, value in after.items() if key != sku},
            'Extension operation changed unselected subjects')
    extension_contracts(installed, manifests)
    extension_contracts(target, manifests)
    eligibility = extension_successor(operation, sku, installed, target, manifests)
    return bound_plan(operation, installed, target, 'coordinated-restore', eligibility=eligibility)


def extension_selection_plan(skus, installed, target, manifests):
    """ONE atomic final-state plan, never a concatenation of single-SKU plans."""
    require(type(skus) in (list, tuple) and 2 <= len(skus) <= 32
            and all(matches(sku, SKU) for sku in skus) and len(skus) == len(set(skus)),
            'Exact bounded extension selection required')
    inventory(installed)
    inventory(target)
    require({k: v for k, v in installed.items() if k != 'extensions'}
            == {k: v for k, v in target.items() if k != 'extensions'},
            'Selection cannot change the platform, installation or Core')
    selected = set(skus)
    before, after = installed['extensions'], target['extensions']
    require(selected <= set(before) and set(before) == set(after)
            and {k: v for k, v in before.items() if k not in selected}
            == {k: v for k, v in after.items() if k not in selected},
            'Selection changed unselected installed subjects')
    extension_contracts(installed, manifests)
    # Validate peer dependencies/conflicts against the joint final state.
    extension_contracts(target, manifests)
    eligibility = [extension_successor('extension-update', sku, installed, target, manifests)
                   for sku in sorted(selected)]
    return bound_plan('extension-bulk-update', installed, target, 'coordinated-restore', eligibility=eligibility)


def verify_observed(expected, observed):
    """Compare the protected live inventory before switch or before reopening."""
    inventory(expected)
    inventory(observed)
    for sku in sorted(set(expected['extensions']) | set(observed['extensions'])):
        require(expected['extensions'].get(sku) == observed['extensions'].get(sku),
                f'Observed extension differs for {sku}')
    require(expected == observed, 'Observed platform, installation or Core identity differs')
