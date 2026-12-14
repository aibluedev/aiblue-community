"""Fixed edition dispatch to existing host kernels; no browser-selected backend."""
from pathlib import Path

from community_docker_inventory import composition_record, observation_compose
from community_observation import ObservationPermits, execution_predecessor
from community_preservation import authenticate_extension_install_admission, authenticate_platform_admission
from community_update_plan import platform, require, verify_community_plan
from provenance import Failure
from community_upgrade_docker import DockerUpgrade


def build_host(agent, inputs, plan, workspace):
    if agent.edition == 'full':
        from full_independent_update import build_full_host
        return build_full_host(agent, inputs, plan, workspace)
    require(agent.edition == 'community', 'Known host edition required')

    class CommunityIndependentHost(DockerUpgrade):
        def admit_independent_operand(self, candidate):
            from community_update_public import Unavailable
            require(candidate == plan and candidate['before']['source_sha'] == self.old['source_sha'],
                    'Community independent operand differs')
            if candidate['operation'] == 'extension-install':
                self.admit_inactive_install(candidate)
                return
            edge = inputs.edge
            if candidate['operation'] != 'community-update' or edge is None:
                raise Unavailable('native_execution_unqualified')
            try:
                verified = verify_community_plan(edge.record, edge.signature, edge.public_key,
                    agent.fingerprint, candidate['before'], inputs.target.state, inputs.manifests)
                require(verified == candidate and platform(candidate['before']) == inputs.installed.state,
                        'Signed Community execution operand differs')
                permits = ObservationPermits(agent.root, agent.state)
                original = execution_predecessor(self.work, self.private)
                self.signed_preservation_sha256 = authenticate_platform_admission(
                    permits, candidate, original, agent.public_key, agent.fingerprint)
            except (OSError, ValueError, KeyError, TypeError, Failure):
                raise Unavailable('native_execution_unqualified') from None

        def admit_inactive_install(self, candidate):
            from community_update_public import Unavailable

            try:
                require(inputs.edge is None and inputs.baseline is not None
                        and platform(candidate['before']) == inputs.installed.state,
                        'Signed unchanged Community platform required')
                permits = ObservationPermits(agent.root, agent.state)
                original = execution_predecessor(self.work, self.private)
                # The forward transaction separately checks initial delivery authority.
                self.signed_preservation_sha256 = authenticate_extension_install_admission(
                    permits, candidate, original, agent.public_key, agent.fingerprint)
            except (OSError, ValueError, KeyError, TypeError, Failure):
                raise Unavailable('native_execution_unqualified') from None

    target = inputs.data['target'] if plan['operation'] == 'community-update' else inputs.data['installed']
    # Only source aliases needed by the legacy constructor; preserve the signed
    # v2 statement unchanged elsewhere. Never label this projection a v1 proof.
    proof = {**inputs.statement, 'from_source': inputs.installed.state['source_sha'],
             'to_source': plan['after']['source_sha']}
    backend = CommunityIndependentHost(agent.root, Path(target['root']), Path(target['record']), agent.fingerprint,
                                       proof, workspace, observation_state=agent.state)
    composition = composition_record(execution_predecessor(backend.work, backend.private))
    require(composition['project'] == backend.bootstrap['project'] and composition['inventory'] == plan['before'],
            'Community predecessor differs from the admitted execution inventory')
    backend.base = observation_compose(composition, backend.private / 'compose.env')
    return backend
