"""Authenticated package admission for the shared Community host transaction."""
from dataclasses import dataclass
import hashlib
import json
from pathlib import Path

from community_compatibility import verify_record
from community_extension_payload import Package, Subject
from community_runtime_composition import materialize, verify_package_files
from community_update_plan import MANIFEST, extension_plan, extension_selection_plan, verify_community_plan, verify_observed
from community_upgrade import recover, transition


@dataclass(frozen=True)
class SignedExtension:
    record: Path
    signature: Path
    public_key: Path
    archive: Path


@dataclass(frozen=True)
class SignedCommunityEdge:
    record: Path
    signature: Path
    public_key: Path


@dataclass(frozen=True)
class SignedPlatformBaseline:
    record: Path
    signature: Path
    public_key: Path


def authenticated_packages(inputs, trusted_signers):
    """Project only signed manifest fields. Trust comes from host configuration."""
    manifests = {}
    packages = {}
    for (sku, expected_digest), source in inputs.items():
        manifest, digest = verify_record(source.record, source.signature, source.public_key,
                                         trusted_signers[sku])
        version = manifest.get('schema')
        fields = MANIFEST | {'schema', 'payload_bytes', 'files', 'registrations'}
        if version == 'aiblue.community.extension-package.v2':
            fields |= {'autoload'}
        if (set(manifest) != fields
                or version not in ('aiblue.community.extension-package.v1', 'aiblue.community.extension-package.v2')
                or manifest['sku'] != sku or digest != expected_digest or digest in manifests):
            raise ValueError('Unexpected signed extension package identity')
        manifests[digest] = {name: manifest[name] for name in MANIFEST}
        packages[digest] = Package(
            source.archive, digest, Subject(manifest['payload_bytes'], manifest['payload_sha256']),
            {name: Subject(**descriptor) for name, descriptor in manifest['files'].items()},
            manifest['registrations'], manifest.get('autoload', {}),
        )
    return manifests, packages


class IndependentTransaction:
    """Admission and readbacks around the existing host phase implementation."""

    def __init__(self, host, plan, packages, rebind, workspace, approval_nonce):
        self.host = host
        self.plan = plan
        self.packages = packages
        self.rebind = rebind
        self.workspace = workspace
        self.approval_nonce = approval_nonce

    def __getattr__(self, phase):
        return getattr(self.host, phase)

    def preflight(self):
        # Authorize the read-only observation context before asking the runtime
        # for a complete predecessor snapshot. No installation mutation yet.
        self.host.authorize_operation(self.plan, self.approval_nonce)
        self.host.bind_observation_packages(self.plan, self.packages)
        self.verify_predecessor()
        self.verify_extension_authority()
        entries = self.plan['after']['extensions']
        selected = {sku: self.packages[item['manifest_sha256']] for sku, item in entries.items()}
        candidate, registry, overlay = materialize(self.plan, selected, self.workspace, self.host.runtime_services)
        self.materialized = (candidate, registry, hashlib.sha256(registry.read_bytes()).hexdigest(), selected)
        registrations = json.loads(registry.read_bytes())['registrations']
        self.host.bind_composition(self.plan, candidate, registrations)
        self.host.preflight()
        self.host.bind_runtime(self.plan, registry, overlay)
        self.verify_materialization()
        self.host.verify_composition(self.plan)
        return self.host.accepted_observation(self.plan, 'before')

    def verify_extension_authority(self):
        eligibility = self.plan['eligibility']
        if eligibility is None:
            return
        entries = eligibility if self.plan['operation'] == 'extension-bulk-update' else [eligibility]
        for subject in entries:
            self.host.authorize_extension(subject)

    def verify_predecessor(self):
        if self.rebind() != self.plan:
            raise ValueError('Authenticated update plan changed')
        verify_observed(self.plan['before'], self.host.observe_inventory('before'))

    def verify_materialization(self):
        if self.rebind() != self.plan:
            raise ValueError('Authenticated update plan changed')
        candidate, registry, digest, selected = self.materialized
        verify_package_files(candidate, selected)
        if registry.is_symlink() or hashlib.sha256(registry.read_bytes()).hexdigest() != digest:
            raise ValueError('Runtime registration changed')

    def migrate(self):
        self.verify_predecessor()
        self.verify_materialization()
        self.host.verify_composition(self.plan)
        self.verify_extension_authority()
        self.host.migrate()

    def switch(self):
        self.verify_predecessor()
        self.verify_materialization()
        self.host.verify_composition(self.plan)
        self.verify_extension_authority()
        self.host.switch()
        if self.plan['operation'] == 'extension-install':
            self.host.register_inactive_extension(self.plan)

    def accept_reopen_observation(self):
        self.host.prepare_reopen()
        self.verify_materialization()
        verify_observed(self.plan['after'], self.host.observe_inventory('after'))
        self.host.verify_composition(self.plan)
        return self.host.accepted_observation(self.plan, 'after')

    def reopen(self, reference):
        self.host.verify_accepted_observation(self.plan, 'after', reference)
        self.host.release_ingress()


class IndependentRecovery:
    """Bind existing coordinated restore to the original authenticated plan.

    Host restore and recovery_health must keep ingress closed, authenticate the
    checkpoint and restore data, descriptors, configuration and rights together.
    reopen_recovery releases traffic after readiness and must fail closed.
    These hooks deliberately have no fallback to the legacy reopen method.
    """

    def __init__(self, host, plan, rebind, recovery_nonce, packages, workspace):
        self.host = host
        self.plan = plan
        self.rebind = rebind
        self.recovery_nonce = recovery_nonce
        self.packages, self.workspace = packages, workspace

    def recovery_preflight(self):
        if self.rebind() != self.plan:
            raise ValueError('Authenticated recovery plan changed')
        self.host.authorize_recovery(self.plan, self.recovery_nonce)
        self.host.bind_observation_packages(self.plan, self.packages)
        self.host.recovery_preflight(self.plan)
        entries = self.plan['before']['extensions']
        selected = {sku: self.packages[item['manifest_sha256']] for sku, item in entries.items()}
        before = {'after': self.plan['before'], 'plan_sha256': self.plan['plan_sha256']}
        root, registry, overlay = materialize(before, selected, self.workspace, self.host.runtime_services)
        self.materialized = (root, registry, hashlib.sha256(registry.read_bytes()).hexdigest(), selected)
        self.host.bind_recovery_composition(self.plan, root, registry, overlay, selected)

    def verify_materialization(self):
        if self.rebind() != self.plan:
            raise ValueError('Authenticated recovery plan changed')
        root, registry, digest, selected = self.materialized
        verify_package_files(root, selected)
        if registry.is_symlink() or hashlib.sha256(registry.read_bytes()).hexdigest() != digest:
            raise ValueError('Recovery package registration changed')

    def quiesce(self):
        self.verify_materialization()
        self.host.quiesce_recovery(self.plan)

    def restore(self):
        self.verify_materialization()
        self.host.restore(self.plan)

    def recovery_health(self):
        self.verify_materialization()
        self.host.recovery_health(self.plan)

    def verify_recovery(self):
        self.verify_materialization()
        verify_observed(self.plan['before'], self.host.observe_inventory('recovered'))
        self.host.verify_recovered_composition(self.plan)

    def accept_recovery_reopen_observation(self):
        # Verify a fresh read after the initial recovery verification, while
        # ingress is still closed. No extension eligibility is reissued.
        self.verify_recovery()
        return self.host.accepted_observation(self.plan, 'recovered')

    def reopen_recovery(self, reference):
        self.host.verify_accepted_observation(self.plan, 'recovered', reference)
        self.host.reopen_recovery(self.plan)

    def failure_recovery(self, phase):
        self.host.failure_recovery(self.plan, phase)

    def complete_recovery(self):
        self.host.complete_recovery(self.plan, self.recovery_nonce)


def apply_independent(private, workspace, host, extensions, trusted_signers, installed, target, *,
                      operation, approval_nonce, edge=None, community_signer=None, sku=None, recovery_nonce=None,
                      skus=None):
    """Execute a separately approved update using the one existing transaction.

    The host adapter owns authenticated observations, immutable runtime
    materialization, ingress, migrations, and recovery. No legacy backend can
    use this path without explicitly implementing those operations. An explicit
    recovery_nonce selects restoration of the recorded transaction under the
    same lock. Forward and inverse require separate operator approvals.
    """
    if recovery_nonce is not None and (not isinstance(recovery_nonce, str) or not recovery_nonce):
        raise ValueError('Explicit recovery approval nonce required')
    if not isinstance(approval_nonce, str) or not approval_nonce:
        raise ValueError('Explicit approved operation nonce required')

    def derive():
        manifests, packages = authenticated_packages(extensions, trusted_signers)
        if operation == 'community-update' and edge is not None and sku is None:
            plan = verify_community_plan(edge.record, edge.signature, edge.public_key,
                                         community_signer, installed, target, manifests)
        elif operation in ('extension-install', 'extension-update') and edge is None and sku is not None:
            plan = extension_plan(operation, sku, installed, target, manifests)
        elif operation == 'extension-bulk-update' and edge is None and sku is None and skus is not None:
            plan = extension_selection_plan(skus, installed, target, manifests)
        else:
            raise ValueError('Exact approved operation and subjects required')
        return plan, packages

    plan, packages = derive()
    identity = {'plan_sha256': plan['plan_sha256'], 'approval_nonce': approval_nonce}
    if recovery_nonce is not None:
        adapter = IndependentRecovery(host, plan, lambda: derive()[0], recovery_nonce, packages, workspace)
        return recover(private, identity, adapter, recovery_nonce)
    # Resume is deliberately out of scope until the runtime adapter can
    # reattach the exact staged composition and reconcile interrupted steps.
    adapter = IndependentTransaction(host, plan, packages, lambda: derive()[0], workspace, approval_nonce)
    return transition(private, identity, adapter, fresh_only=True)
