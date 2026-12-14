"""Accepted phase results in the EXISTING one-shot observation lease file.

Trusted host collectors call accept_result after their real readback. This
module is not exposed on the app socket, issues no authority and adds no store,
signer or service. Receipt history is distinct from a still-live read lease.
"""
from copy import deepcopy
import hashlib
import json
import time

from community_observation import ObservationPermits, HEX, digest, record
from community_update_plan import CORE_ID, SKU, fields, inventory, matches, require
from community_upgrade import write

REF = 'aiblue.community.accepted-observation-ref.v1'


def accept_result(permits, capability, value):
    """Accept ONCE after collection, rechecking live job/revocation/TTL under lock.

    value must come from the fixed host collector, never a manifest, browser or
    arbitrary socket action. PHP cannot invoke this host-only function.
    """
    require(isinstance(permits, ObservationPermits) and type(value) is dict
            and len(json.dumps(value, sort_keys=True, separators=(',', ':')).encode()) <= 262144,
            'Bounded real host observation required')
    with permits.locked():
        path, saved = permits.active(capability, consumed=True)
        require('accepted_result' not in saved, 'Observation result already accepted')
        accepted = int(time.time())
        claims = saved['authorization']
        schema = value.get('schema')
        if schema == 'aiblue.community.inventory.v1':
            inventory(value)
            require(value['installation_id'] == claims['installation_id'], 'Observed installation differs')
        elif schema == 'aiblue.community.legacy-state-evidence.v1':
            from community_compiled_adoption import legacy_facts
            phase = 'recovered' if claims['phase'] == 'recovery' else claims['phase']
            legacy_facts(value, phases=(phase,), accepted_at=accepted)
            require(value['request']['operation_id'] == claims['operation_id']
                    and value['request']['installation_id'] == claims['installation_id']
                    and value['host_context_sha256'] == digest({k: v for k, v in claims.items()
                                                              if k not in ('issued_at', 'expires_at')}),
                    'Legacy result differs from the admitted operation')
        elif schema == 'aiblue.community.legacy-components.v1':
            fields(value, {'schema', 'installation_id', 'core_packages', 'extensions'}, 'Exact legacy component result required')
            require(value['installation_id'] == claims['installation_id']
                    and type(value['core_packages']) is dict and type(value['extensions']) is dict
                    and len(value['core_packages']) <= 256 and len(value['extensions']) <= 256
                    and all(matches(k, CORE_ID) and matches(v, HEX) for k, v in value['core_packages'].items())
                    and all(matches(k, SKU) and matches(v, HEX) for k, v in value['extensions'].items()),
                    'Legacy component identities differ')
        elif schema == 'aiblue.community.legacy-module-evidence.v1':
            fields(value, {'schema', 'project', 'cohort_sha256', 'app_container_id', 'runtime_image',
                'probe_sha256', 'module_subjects_sha256', 'module_subject_count', 'scope',
                'native_inventory_claimed', 'rights_verified', 'mutation'}, 'Exact module evidence required')
            require(value['scope'] == 'module-bytes-only' and value['native_inventory_claimed'] is False
                    and value['rights_verified'] is False and value['mutation'] is False,
                    'Module bytes cannot claim rights or native state')
        else:
            raise ValueError('Only fixed metadata observations can be accepted')
        saved['accepted_result'] = {'at': accepted, 'sha256': digest(value), 'value': deepcopy(value)}
        write(path, saved)
        return {'schema': REF, 'lease_sha256': hashlib.sha256(capability.encode()).hexdigest(),
                'authorization_sha256': digest(saved['authorization']),
                'result_sha256': saved['accepted_result']['sha256'], 'accepted_at': accepted}


def read_result(permits, reference, phase, *, current_phase, fresh):
    """Read accepted history bound to the SAME still-authorized operation.

    BEFORE may outlive its lease after timely acceptance. The currently reached
    AFTER/recovery phase retains its own freshness gate. No stale result can
    become a new read authorization or another transaction's evidence.
    """
    require(isinstance(permits, ObservationPermits) and type(fresh) is bool,
            'Existing host observation authority required')
    fields(reference, {'schema', 'lease_sha256', 'authorization_sha256', 'result_sha256', 'accepted_at'},
           'Exact accepted observation reference required')
    require(reference['schema'] == REF and type(reference['accepted_at']) is int
            and all(matches(reference[key], HEX) for key in ('lease_sha256', 'authorization_sha256', 'result_sha256')),
            'Invalid accepted phase reference')
    with permits.locked():
        saved = record(permits.state / ('observation-' + reference['lease_sha256'] + '.json'))
        claims = saved.get('authorization')
        fields(claims, {'schema', 'installation_id', 'operation_id', 'phase', 'purpose',
            'candidate_subject_sha256', 'plan_sha256', 'origin', 'issued_at', 'expires_at'},
            'Exact original observation authorization required')
        accepted = saved.get('accepted_result')
        current = permits.context(current_phase)
        fields(accepted, {'at', 'sha256', 'value'}, 'Phase result was not accepted by the host')
        require(saved.get('consumed') is True and type(claims['issued_at']) is int
                and type(claims['expires_at']) is int and type(accepted['at']) is int
                and claims['issued_at'] <= accepted['at'] < claims['expires_at']
                and accepted['at'] <= int(time.time())
                and 0 < claims['expires_at'] - claims['issued_at'] <= 300
                and accepted['at'] == reference['accepted_at']
                and digest(claims) == reference['authorization_sha256']
                and accepted['sha256'] == reference['result_sha256'] == digest(accepted['value'])
                and claims['phase'] == phase
                and {**{k: v for k, v in claims.items() if k not in ('issued_at', 'expires_at')},
                     'phase': current_phase} == current,
                'Accepted observation belongs to another or revoked operation')
        if fresh:
            require(int(time.time()) < claims['expires_at'], 'Current phase observation expired')
            if accepted['value'].get('schema') == 'aiblue.community.legacy-state-evidence.v1':
                require(int(time.time()) < accepted['value']['request']['expires_at'],
                        'Current legacy phase observation expired')
        return deepcopy(accepted['value']), accepted['at'], deepcopy(current)


def capture_legacy_phase(call, project, expected_cohort, program, program_sha256, request, permits):
    """One consumed lease around the existing fixed legacy collector.

    Does not collect Core metadata, materialize packages or grant native Apply.
    Any exception leaves the lease consumed and without an accepted result.
    """
    from community_legacy_adoption import observe_legacy_state
    phase = 'recovery' if request['phase'] == 'recovered' else request['phase']
    remaining = request['expires_at'] - int(time.time())
    require(type(remaining) is int and 0 < remaining <= 120, 'Fresh phase request required')
    lease = permits.issue(phase, ttl=remaining)
    permits.consume(lease['capability'])
    value = observe_legacy_state(call, project, expected_cohort, program, program_sha256, request, permits)
    return accept_result(permits, lease['capability'], value)


def capture_legacy_components(host, permits, phase):
    """Bind the existing fixed host inventory query, never a supplied Core map.

    This legacy host-authorized metadata query is not the PHP whole-state v2
    protocol and does not claim its scope/completeness. No tenant actor is made.
    """
    from community_upgrade_docker import DockerUpgrade
    require(isinstance(host, DockerUpgrade) and host.observation_permits is permits
            and phase in ('before', 'recovery'), 'Bound original Community backend required')
    lease = permits.issue(phase, ttl=120)
    permits.consume(lease['capability'])
    observed = host.installed_inventory()
    fields(observed, {'core_packages', 'extensions'}, 'Exact original host inventory required')
    value = {'schema': 'aiblue.community.legacy-components.v1',
             'installation_id': lease['authorization']['installation_id'], **observed}
    return accept_result(permits, lease['capability'], value)
