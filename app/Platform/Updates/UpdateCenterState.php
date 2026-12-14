<?php

namespace App\Platform\Updates;

use UnexpectedValueException;

/** Bounded data-only public projection from the existing host coordinator. Never authority. */
final class UpdateCenterState
{
    private const REASONS = ['coordinator_unavailable', 'not_configured', 'artifact_v2_unavailable', 'observation_unavailable', 'observation_expired', 'observation_revoked', 'projection_too_large', 'incompatible_selection', 'selection_stale', 'preview_unavailable', 'native_execution_unqualified', 'entitlement_authority_unavailable', 'runtime_registration_attestation_unavailable', 'source_untrusted', 'operation_in_progress'];

    /**
     * @return array<string, mixed>
     */
    public static function fromHost(mixed $value): array
    {
        $value = self::fields($value, ['schema', 'state', 'reason', 'observation', 'releases', 'preview', 'history', 'capabilities']);
        self::require($value['schema'] === 'aiblue.updates.public.v1' && in_array($value['state'], ['available', 'unavailable'], true), 'schema');
        self::require($value['reason'] === null || in_array($value['reason'], self::REASONS, true), 'reason');
        $caps = self::fields($value['capabilities'], ['preview', 'freeze', 'apply', 'bulk_apply']);
        self::require(is_bool($caps['preview']) && is_bool($caps['freeze']) && is_bool($caps['apply']) && $caps['bulk_apply'] === false, 'capabilities');
        self::require($value['state'] !== 'unavailable' || (! $caps['preview'] && ! $caps['freeze'] && ! $caps['apply']), 'unavailable');
        if ($value['observation'] !== null) {
            self::observation($value['observation']);
        }
        self::require($value['state'] !== 'available' || $value['observation'] !== null, 'observation');
        $ids = [];
        foreach (self::list($value['releases']) as $release) {
            self::fields($release, ['id', 'kind', 'sku', 'version', 'source_sha', 'manifest_sha256', 'published_at', 'notes']);
            self::digest($release['id']);
            self::digest($release['manifest_sha256']);
            self::require(! isset($ids[$release['id']]), 'release_duplicate');
            $ids[$release['id']] = true;
            self::require(in_array($release['kind'], ['platform', 'extension'], true) && $release['notes'] === null, 'release');
            if ($release['kind'] === 'extension') {
                self::sku($release['sku']);
                self::version($release['version']);
                self::require($release['source_sha'] === null, 'extension_source');
            } else {
                self::require($release['sku'] === null, 'platform_sku');
                self::source($release['source_sha']);
                self::require($release['version'] === null || (is_string($release['version']) && preg_match('/\A[A-Za-z0-9_.+ -]{1,96}\z/', $release['version']) === 1), 'platform_version');
            }
            if ($release['published_at'] !== null) {
                self::timestamp($release['published_at']);
            }
        }
        if ($value['preview'] !== null) {
            $preview = self::fields($value['preview'], ['sha256', 'plan_sha256', 'observation_sha256', 'selection', 'operation', 'before', 'after', 'state', 'execution']);
            foreach (['sha256', 'plan_sha256', 'observation_sha256'] as $key) {
                self::digest($preview[$key]);
            }
            $selection = self::list($preview['selection'], 32);
            self::require(count($selection) > 0 && count(array_unique($selection, SORT_REGULAR)) === count($selection), 'selection');
            foreach ($selection as $selected) {
                self::digest($selected);
            }
            self::require(in_array($preview['operation'], ['community-update', 'extension-update', 'extension-bulk-update'], true)
                && in_array($preview['state'], ['preview', 'frozen'], true) && $preview['execution'] === 'not_started', 'preview');
            self::composition($preview['before']);
            self::composition($preview['after']);
            $observation = $value['observation'];
            self::require($observation !== null && $preview['observation_sha256'] === $observation['sha256'], 'plan_epoch');
            self::require($preview['before']['installation_id'] === $preview['after']['installation_id']
                && $preview['before']['installation_id'] === $observation['installation_id'], 'plan_installation');
            $platform = $observation['platform'];
            unset($platform['version']);
            $observed = ['schema' => 'aiblue.community.inventory.v1', 'installation_id' => $observation['installation_id'],
                ...$platform, 'core_packages' => $observation['core_packages'], 'extensions' => []];
            foreach ($observation['extensions'] as $extension) {
                $sku = $extension['sku'];
                unset($extension['sku'], $extension['registration'], $extension['entitlement']);
                $observed['extensions'][$sku] = $extension;
            }
            // This is a data join, not a new eligibility or host-authority decision.
            self::require(self::canonical($preview['before']) === self::canonical($observed), 'plan_before');
        }
        self::require(! $caps['apply'] || ($value['preview'] !== null
            && $value['preview']['operation'] === 'community-update'
            && $value['preview']['state'] === 'frozen'), 'platform_apply_capability');
        foreach (self::list($value['history'], 20) as $entry) {
            self::fields($entry, ['operation_id', 'plan_sha256', 'state', 'phase', 'kind', 'occurred_at']);
            if ($entry['operation_id'] !== null) {
                self::require(is_string($entry['operation_id']) && preg_match('/\A[0-9a-f]{32}\z/', $entry['operation_id']) === 1, 'operation');
            }
            if ($entry['plan_sha256'] !== null) {
                self::digest($entry['plan_sha256']);
            }
            self::require(in_array($entry['state'], ['in_progress', 'completed', 'interrupted', 'recovered', 'reconciliation_required'], true)
                && in_array($entry['kind'], ['forward', 'recovery'], true)
                && in_array($entry['phase'], [null, 'preflight', 'quiesce', 'backup', 'load', 'migrate', 'switch', 'health', 'reopen', 'restore', 'recovery_health', 'verify_recovery', 'reopen_recovery'], true), 'history');
            if ($entry['occurred_at'] !== null) {
                self::timestamp($entry['occurred_at']);
            }
        }

        if ($value['observation'] !== null) {
            $value['observation']['core_packages'] = (object) $value['observation']['core_packages'];
        }
        if ($value['preview'] !== null) {
            foreach (['before', 'after'] as $key) {
                $value['preview'][$key]['core_packages'] = (object) $value['preview'][$key]['core_packages'];
                $value['preview'][$key]['extensions'] = (object) $value['preview'][$key]['extensions'];
            }
        }

        return $value;
    }

    private static function observation(mixed $value): void
    {
        $value = self::fields($value, ['sha256', 'observed_at', 'installation_id', 'platform', 'core_packages', 'extensions']);
        self::digest($value['sha256']);
        self::timestamp($value['observed_at']);
        self::uuid($value['installation_id']);
        $platform = self::fields($value['platform'], ['source_sha', 'package_sha256', 'platform', 'platform_contract', 'version']);
        self::require($platform['version'] === null, 'observed_platform_version');
        unset($platform['version']);
        self::platform($platform);
        self::cores($value['core_packages']);
        $seen = [];
        foreach (self::list($value['extensions']) as $extension) {
            self::fields($extension, ['sku', 'version', 'manifest_sha256', 'payload_sha256', 'active', 'revision', 'configuration_sha256', 'rights_sha256', 'registration', 'entitlement']);
            self::sku($extension['sku']);
            self::require(! isset($seen[$extension['sku']]), 'extension_duplicate');
            $seen[$extension['sku']] = true;
            foreach (['registration' => 'runtime_registration_attestation_unavailable', 'entitlement' => 'entitlement_authority_unavailable'] as $key => $reason) {
                $state = self::fields($extension[$key], ['state', 'reason']);
                self::require($state['state'] === 'unavailable' && $state['reason'] === $reason, $key);
            }
            unset($extension['sku'], $extension['registration'], $extension['entitlement']);
            self::extension($extension);
        }
    }

    private static function composition(mixed $value): void
    {
        $value = self::fields($value, ['schema', 'installation_id', 'source_sha', 'package_sha256', 'platform', 'platform_contract', 'core_packages', 'extensions']);
        self::require($value['schema'] === 'aiblue.community.inventory.v1', 'inventory');
        self::uuid($value['installation_id']);
        self::platform(array_intersect_key($value, array_flip(['source_sha', 'package_sha256', 'platform', 'platform_contract'])));
        self::cores($value['core_packages']);
        self::require(is_array($value['extensions']) && count($value['extensions']) <= 256, 'extensions');
        foreach ($value['extensions'] as $sku => $extension) {
            self::sku($sku);
            self::extension($extension);
        }
    }

    private static function platform(mixed $value): void
    {
        $value = self::fields($value, ['source_sha', 'package_sha256', 'platform', 'platform_contract']);
        self::source($value['source_sha']);
        self::digest($value['package_sha256']);
        self::require($value['platform'] === 'linux/amd64' && is_string($value['platform_contract']) && preg_match('/\A[a-z0-9][a-z0-9._-]{0,95}\z/', $value['platform_contract']) === 1, 'platform');
    }

    private static function cores(mixed $value): void
    {
        self::require(is_array($value) && count($value) <= 256, 'cores');
        foreach ($value as $id => $digest) {
            self::require((is_string($id) || is_int($id)) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._@+-]{0,127}\z/', (string) $id) === 1, 'core_id');
            self::digest($digest);
        }
    }

    private static function extension(mixed $value): void
    {
        $value = self::fields($value, ['version', 'manifest_sha256', 'payload_sha256', 'active', 'revision', 'configuration_sha256', 'rights_sha256']);
        self::version($value['version']);
        self::uuid($value['revision']);
        self::require(is_bool($value['active']), 'activation');
        foreach (['manifest_sha256', 'payload_sha256', 'configuration_sha256', 'rights_sha256'] as $key) {
            self::digest($value[$key]);
        }
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function canonical(array $value): array
    {
        foreach ($value as &$entry) {
            if (is_array($entry)) {
                $entry = self::canonical($entry);
            }
        }
        unset($entry);
        ksort($value, SORT_STRING);

        return $value;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function fields(mixed $value, array $keys): array
    {
        self::require(is_array($value), 'record');
        $actual = array_keys($value);
        sort($actual);
        sort($keys);
        self::require($actual === $keys, 'fields');

        return $value;
    }

    private static function require(bool $condition, string $field): void
    {
        if (! $condition) {
            throw new UnexpectedValueException('update_center_protocol_'.$field);
        }
    }

    private static function digest(mixed $value): void
    {
        self::require(is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1, 'digest');
    }

    private static function source(mixed $value): void
    {
        self::require(is_string($value) && preg_match('/\A[0-9a-f]{40}\z/', $value) === 1, 'source');
    }

    private static function sku(mixed $value): void
    {
        self::require(is_string($value) && strlen($value) <= 96 && preg_match('/\A[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+\z/', $value) === 1, 'sku');
    }

    private static function version(mixed $value): void
    {
        self::require(is_string($value) && preg_match('/\A(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\z/', $value) === 1, 'version');
    }

    private static function uuid(mixed $value): void
    {
        self::require(is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value) === 1, 'installation');
    }

    private static function timestamp(mixed $value): void
    {
        self::require(is_int($value) && $value > 0 && $value <= 9007199254740991, 'timestamp');
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value, int $maximum = 256): array
    {
        self::require(is_array($value) && array_is_list($value) && count($value) <= $maximum, 'list');

        return $value;
    }
}
