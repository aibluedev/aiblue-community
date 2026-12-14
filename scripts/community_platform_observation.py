"""Authenticated package projection for the existing host inventory reader.

No live installation or runtime acceptance is implied by this projection. The
host must independently match Docker images/descriptors and the application
snapshot before combining it into an observed inventory. No plan is an input.
"""
from copy import deepcopy
from dataclasses import dataclass
import hashlib
import json
from pathlib import Path
import os
import stat
from typing import Optional

import community_package_provenance as package
from community_compatibility import bounded, unique_fields, verify_record
from community_update_plan import (CORE_ID, EDGE, PLATFORM, RECOVERY, dependency_contract,
                                   fields, inventory, platform, require)
import provenance


BASELINE = 'aiblue.platform.baseline.v1'


@dataclass(frozen=True)
class PlatformSubject:
    state: dict
    images: dict
    edge_sha256: Optional[str]
    endpoint: str
    baseline_sha256: Optional[str] = None


def authenticated_baseline(root, record, binding, signature, public_key, fingerprint, *, edition):
    """Bind a clean artifact to its signed ABI without a platform transition."""
    root, record = Path(root), Path(record)
    require(root.resolve() == root and root.is_dir() and record.resolve() == record and record.is_dir(),
            'Canonical authenticated package and signature directories required')
    require(edition in ('community', 'full'), 'Known platform baseline edition required')
    manifest_name = package.MANIFEST
    if edition == 'full':
        import full_package
        manifest_name = full_package.MANIFEST
    raw = bounded(root / manifest_name)
    manifest = json.loads(raw, object_pairs_hook=unique_fields)
    if edition == 'community':
        source = manifest.get('source_sha')
        require(isinstance(source, str) and provenance.SHA.fullmatch(source), 'Exact baseline source required')
        verified = package.verify(root, record, source, fingerprint)
        require(verified.get('signed') is True, 'Authenticated Community package required')
    else:
        require(manifest.get('edition') == 'full' and manifest.get('from_source', False) is None,
                'Only the signed Full clean installer may bind a baseline')
        source = manifest['to_source']
        verified = full_package.verify(root, record, None, source, fingerprint)
        require(verified == manifest, 'Authenticated Full clean package required')

    binding = Path(binding)
    statement, binding_sha = verify_record(binding, Path(signature), Path(public_key), fingerprint)
    fields(statement, {'schema', 'edition', 'installed'}, 'Exact signed platform baseline required')
    require(statement['schema'] == BASELINE and statement['edition'] == edition, 'Signed platform baseline edition differs')
    fields(statement['installed'], PLATFORM, 'Exact signed baseline endpoint required')
    state = platform(statement['installed'])
    require(state['source_sha'] == source and state['package_sha256'] == hashlib.sha256(raw).hexdigest()
            and state['platform'] == manifest.get('platform'), 'Signed baseline does not bind the verified installer')
    require(bounded(root / manifest_name) == raw and bounded(record / manifest_name) == raw
            and hashlib.sha256(bounded(binding)).hexdigest() == binding_sha,
            'Authenticated baseline inputs changed during observation')
    return PlatformSubject(state, deepcopy(verified['images']), None, 'baseline', binding_sha)


def authenticated_platform(root, record, edge, signature, public_key, fingerprint):
    """Join verified package bytes to exactly one authenticated v2 endpoint.

    package_sha256 is the digest of community-provenance.json, NOT the image or
    transport archive. The ABI comes only from a signed endpoint matching the
    verified package source, manifest digest and platform. Legacy v1 edges have
    no mapping and intentionally fail closed. Caller supplies the configured
    host trust pin; this function does not nominate a signer or sign anything.
    """
    root, record = Path(root), Path(record)
    edge, signature, public_key = Path(edge), Path(signature), Path(public_key)
    require(root.resolve() == root and root.is_dir() and record.resolve() == record and record.is_dir(),
            'Canonical authenticated package and signature directories required')
    raw = bounded(root / package.MANIFEST)
    manifest = json.loads(raw, object_pairs_hook=unique_fields)
    require(type(manifest) is dict and isinstance(manifest.get('source_sha'), str)
            and provenance.SHA.fullmatch(manifest['source_sha']) is not None,
            'Exact installed package source required')
    # Existing official signature, exact curated subjects and runtime inventory
    # verification are reused unchanged. A metadata digest alone is insufficient.
    verified = package.verify(root, record, manifest['source_sha'], fingerprint)
    require(verified.get('signed') is True, 'Authenticated Community package required')
    statement, edge_sha256 = verify_record(edge, signature, public_key, fingerprint)
    fields(statement, {'schema', 'from', 'to', 'core_packages', 'recovery'},
           'Exact signed platform edge required')
    require(statement['schema'] == EDGE, 'Signed v2 platform mapping required; legacy conversion is unqualified')
    endpoints = {}
    for name in ('from', 'to'):
        fields(statement[name], PLATFORM, 'Exact signed platform endpoint required')
        endpoints[name] = platform(statement[name])
    require(endpoints['from']['source_sha'] != endpoints['to']['source_sha']
            and endpoints['from']['package_sha256'] != endpoints['to']['package_sha256']
            and isinstance(statement['recovery'], str) and statement['recovery'] in RECOVERY
            and dependency_contract(statement['core_packages'], CORE_ID, provenance.DIGEST),
            'Unsupported signed platform mapping')
    identity = {'source_sha': manifest['source_sha'],
                'package_sha256': hashlib.sha256(raw).hexdigest(), 'platform': manifest.get('platform')}
    matches = [name for name, endpoint in endpoints.items()
               if all(endpoint[key] == value for key, value in identity.items())]
    require(len(matches) == 1, 'Verified package has no unique authenticated platform mapping')
    # Reject substitution during either verifier. No unsigned metadata or plan
    # endpoint can replace the bytes that were actually checked above.
    require(bounded(root / package.MANIFEST) == raw and bounded(record / package.MANIFEST) == raw
            and hashlib.sha256(bounded(edge)).hexdigest() == edge_sha256,
            'Authenticated platform inputs changed during observation')
    selected = matches[0]
    return PlatformSubject(deepcopy(endpoints[selected]), deepcopy(verified['images']), edge_sha256, selected)


def verify_platform_images(composition, package_root, subject, runtime_services):
    """Read-only package/image binding; no application observation is implied."""
    package_root = Path(package_root)
    require(type(runtime_services) is tuple and 'app' in runtime_services
            and len(set(runtime_services)) == len(runtime_services), 'Exact runtime cohort required')
    product = {service: 'runtime' for service in runtime_services}
    product.update({'web': 'web', 'parser': 'parser', 'word-parser': 'word-parser',
                    'audio-parser': 'audio', 'website-fetcher': 'website-fetcher'})
    require(set(product) <= set(composition['services']), 'Incomplete authenticated product image cohort')
    require(package_root.is_absolute() and package_root.resolve() == package_root,
            'Canonical retained platform package required')
    manifest_raw = bounded(package_root / package.MANIFEST)
    manifest = json.loads(manifest_raw, object_pairs_hook=unique_fields)
    require(hashlib.sha256(manifest_raw).hexdigest() == subject.state['package_sha256']
            and manifest['images'] == subject.images, 'Alias archive belongs to a different platform package')
    archive = package.safe(package_root, 'pilot-images.tar.gz')
    require(provenance.digest(archive) == manifest['subjects']['pilot-images.tar.gz']['sha256'],
            'Alias archive differs from authenticated platform package')
    # OCI aliases are accepted only through the config->manifest relation in
    # the same archive that the retained package verifier authenticated.
    aliases = package.loaded_manifest_ids(package_root, subject.images)
    for service, name in product.items():
        image = subject.images[name]
        require(composition['services'][service] in {image['id'], aliases.get(image['tag'])},
                'Composition image is not an authenticated package subject')



def observe_composition(composition_path, package_root, platform_reader, packages, call, application_state,
                        *, project, runtime_services, stopped=(), check=False, image_verifier=None, env_file=None):
    """Join actual Docker/package/application readbacks under host authority.

    Paths and callbacks are fixed by the authenticated host coordinator. The
    expected composition is protected metadata, never an application response.
    platform_reader re-verifies the retained package and signed v2 endpoint;
    application_state uses the existing one-shot complete-snapshot admission.
    This performs no staging, container start, activation or traffic release.
    """
    from community_docker_inventory import (composition_record, observation_compose, observe_docker_inventory,
                                           verify_docker_composition)
    from community_observation import private_bytes
    from community_runtime_composition import (MOUNT, MOUNT_INSPECT, observe_inventory,
                                               validate_application_state, verify_package_files,
                                               verify_runtime_mounts)

    composition_path, package_root = Path(composition_path), Path(package_root)
    original = private_bytes(composition_path)
    composition = composition_record(composition_path)
    expected = composition['inventory']
    subject = platform_reader()
    require(isinstance(subject, PlatformSubject) and platform(expected) == subject.state,
            'Observed package platform differs from protected composition')
    (image_verifier or verify_platform_images)(composition, package_root, subject, runtime_services)

    compose = observation_compose(composition, env_file)
    cohort = {'project': project, 'services': tuple(composition['services']), 'stopped': stopped, 'env_file': env_file}

    def observe_runtime(root):
        if not check:
            return observe_inventory(expected, root, packages, application_state, lambda: platform_reader().state)
        snapshot = validate_application_state(application_state())
        require(set(snapshot['extensions']) == set(expected['extensions'])
                and all(snapshot['extensions'][sku]['version'] == entry['version']
                        for sku, entry in expected['extensions'].items()), 'Observed package versions differ')
        # Read current activation/configuration/rights from the admitted snapshot.
        expected_live = {**expected, 'core_packages': snapshot['core_packages'],
                         'extensions': {sku: {**entry, **snapshot['extensions'][sku]}
                                        for sku, entry in expected['extensions'].items()}}
        return observe_inventory(expected_live, root, packages, lambda: snapshot, lambda: platform_reader().state)

    def read_live():
        # The complete Docker cohort is checked by observe_docker_inventory
        # before this callback runs. Inspect only fixed package mount metadata.
        cid = call(compose + ['ps', '-a', '-q', 'app']).decode().strip()
        raw = call(['docker', 'inspect', '--format', MOUNT_INSPECT, cid])
        require(isinstance(raw, bytes) and len(raw) <= 16384, 'Bounded package mount readback required')
        mounts = [json.loads(line, object_pairs_hook=unique_fields) for line in raw.splitlines() if line.strip()]
        if not mounts and subject.baseline_sha256 is not None and not expected['extensions'] and not packages:
            # The clean installer has no package mounts. Check the whole PHP cohort,
            # including ancestor and nested mount targets, around the live readback.
            verify_runtime_mounts(call, compose, None, None, runtime_services)
            result = observe_runtime(None)
            verify_runtime_mounts(call, compose, None, None, runtime_services)
            return result
        require(len(mounts) == 2 and all(type(m) is dict and set(m) == {
            'source', 'target', 'type', 'writable'} for m in mounts), 'Exact package mount pair required')
        by_target = {m['target']: m for m in mounts}
        require(set(by_target) == {MOUNT, MOUNT + '.registry.json'}
                and all(m['type'] == 'bind' and m['writable'] is False
                        and isinstance(m['source'], str) for m in mounts), 'Read-only package mount pair required')
        root = Path(by_target[MOUNT]['source'])
        registry = Path(by_target[MOUNT + '.registry.json']['source'])
        for path, directory in ((root, True), (registry, False)):
            info = path.lstat()
            require(path.is_absolute() and path.resolve() == path and info.st_uid == os.geteuid()
                    and not info.st_mode & 0o222
                    and (stat.S_ISDIR(info.st_mode) if directory else stat.S_ISREG(info.st_mode)),
                    'Immutable authenticated package mount source required')
        registry_raw = bounded(registry)
        data = json.loads(registry_raw, object_pairs_hook=unique_fields)
        require(type(data) is dict and set(data) == {
            'schema', 'plan_sha256', 'extensions', 'registrations', 'autoload', 'files'}
            and data['schema'] == 'aiblue.community.package-registrations.v2'
            and isinstance(data['plan_sha256'], str) and provenance.DIGEST.fullmatch(data['plan_sha256'])
            and type(data['extensions']) is dict and set(data['extensions']) == set(expected['extensions']),
            'Installed package registry differs')
        inventory({**expected, 'extensions': data['extensions']})
        # Registry lifecycle fields are historical installation metadata. Live
        # activation/configuration/rights/revision come ONLY from the admitted
        # application snapshot, so activation needs no package redistribution.
        require(all(all(data['extensions'][sku][key] == entry[key]
                        for key in ('version', 'manifest_sha256', 'payload_sha256'))
                    for sku, entry in expected['extensions'].items()), 'Installed package identity differs')
        registrations, autoload, files, classes = {}, {}, {}, set()
        for sku, item in packages.items():
            for name, relative in {**item.autoload, **item.registrations}.items():
                require(name.lower() not in classes, 'Duplicate installed package class')
                classes.add(name.lower())
                autoload[name] = sku + '/' + relative
            registrations.update({name: sku + '/' + relative for name, relative in item.registrations.items()})
            files.update({sku + '/' + name: {'bytes': pin.bytes, 'sha256': pin.sha256}
                          for name, pin in item.files.items()})
        require(data['registrations'] == registrations and data['autoload'] == autoload
                and data['files'] == files, 'Registry is not derived from authenticated packages')
        verify_runtime_mounts(call, compose, root, registry, runtime_services)
        result = observe_runtime(root)
        require(bounded(registry) == registry_raw, 'Installed package registry changed during observation')
        verify_package_files(root, packages)
        verify_runtime_mounts(call, compose, root, registry, runtime_services)
        return result

    if check:
        verify_docker_composition(composition_path, call, **cohort)
        result = read_live()
    else:
        result = observe_docker_inventory(composition_path, call, read_live, **cohort)
    # A container appearing/restarting with drift during the snapshot must not
    # escape the complete-cohort guard. Recheck Docker without querying PHP twice.
    if check:
        verify_docker_composition(composition_path, call, **cohort)
    else:
        observe_docker_inventory(composition_path, call, lambda: result, **cohort)
    require(private_bytes(composition_path) == original and platform_reader() == subject,
            'Authenticated inventory inputs changed during observation')
    return result
