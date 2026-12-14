<?php

namespace App\Platform\Modules\InstalledState;

use App\Contracts\InstalledExtensionStateReader;
use App\Contracts\InstalledStateScopeAuthority;
use App\Platform\AI\PrivateRuntimePackage;
use App\Platform\Modules\ModuleRights;
use RuntimeException;

/** Fixed digest protocol; no package loading, private-table assumptions or entitlement changes. */
final class InstalledStateAggregator
{
    /** @var array<string,InstalledExtensionStateReader> */
    private array $readers = [];

    /**
     * @param iterable<mixed> $readers Untrusted container registrations are validated before storage. */
    public function __construct(iterable $readers)
    {
        foreach ($readers as $reader) {
            if (! $reader instanceof InstalledExtensionStateReader) {
                throw new RuntimeException('installed_state_reader_registry_invalid');
            }
            $module = $reader->moduleId();
            if (! preg_match('/\A[a-z][a-z0-9]*(?:[._-][a-z0-9]+)+\z/', $module) || strlen($module) > 128 || isset($this->readers[$module])) {
                throw new RuntimeException('installed_state_reader_registry_invalid');
            }
            $this->readers[$module] = $reader;
        }
    }

    private function validDigest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }

    /** @return array<string, mixed> */
    public function observe(InstalledStateScopeAuthority $authority): array
    {
        $calls = 0;
        $result = null;
        $authority->readSnapshot(function (InstalledStateSnapshot $snapshot) use (&$calls, &$result): void {
            $calls++;
            if ($calls !== 1) {
                $result = null;
                throw new RuntimeException('installed_state_snapshot_reentered');
            }
            $modules = $snapshot->moduleIds;
            sort($modules, SORT_STRING);
            foreach ($modules as $module) {
                if (! isset($this->readers[$module])) {
                    throw new RuntimeException('installed_state_reader_missing');
                }
            }
            $scopes = $snapshot->scopes;
            usort($scopes, fn ($a, $b) => strcmp($a->key(), $b->key()));
            $scopeDigest = $this->digest(array_map(fn ($scope) => $scope->toArray(), $scopes));
            $extensions = [];
            foreach ($modules as $module) {
                $configuration = [];
                $rights = [];
                foreach ($scopes as $scope) {
                    $state = $this->readers[$module]->read($scope);
                    $keys = array_keys($state);
                    sort($keys, SORT_STRING);
                    if ($keys !== ['configuration_sha256', 'rights_sha256']) {
                        throw new RuntimeException('installed_state_reader_result_invalid');
                    }
                    foreach ($state as $digest) {
                        if (! $this->validDigest($digest)) {
                            throw new RuntimeException('installed_state_reader_result_invalid');
                        }
                    }
                    $configuration[] = ['scope' => $scope->toArray(), 'sha256' => $state['configuration_sha256']];
                    $rights[] = ['scope' => $scope->toArray(), 'sha256' => $state['rights_sha256']];
                }
                $extensions[$module] = [
                    'configuration_sha256' => $this->digest(['schema' => 'aiblue.extension-state-aggregate.v1', 'installation_id' => $snapshot->installationId, 'module_id' => $module, 'kind' => 'configuration', 'scopes' => $configuration]),
                    'rights_sha256' => $this->digest(['schema' => 'aiblue.extension-state-aggregate.v1', 'installation_id' => $snapshot->installationId, 'module_id' => $module, 'kind' => 'rights', 'scopes' => $rights]),
                ];
            }
            $result = ['schema' => 'aiblue.community-installed-state.v1', 'installation_id' => $snapshot->installationId, 'scope_sha256' => $scopeDigest, 'scope_count' => count($scopes), 'extensions' => (object) $extensions];
        });
        if ($calls !== 1 || $result === null) {
            throw new RuntimeException('installed_state_snapshot_missing');
        }

        return $result;
    }

    /**
     * Runtime-only DTO; one admitted snapshot and persisted installation, not code availability.
     *
     * @return array<string, mixed>
     */
    public function observeRuntime(PostgresInstalledStateScopeAuthority $authority): array
    {
        $calls = 0;
        $result = null;
        $authority->readSnapshot(function (InstalledStateSnapshot $snapshot) use ($authority, &$calls, &$result): void {
            if (++$calls !== 1) {
                throw new RuntimeException('installed_state_snapshot_reentered');
            }
            $root = new InstalledStateScope($snapshot->installationId);
            $authority->assertActiveScope($root);
            $states = [];
            foreach ($authority->readConnection()->select('SELECT id,version,active::int AS active,revision FROM public.official_module_states ORDER BY id') as $row) {
                $keys = array_keys((array) $row);
                sort($keys, SORT_STRING);
                if ($keys !== ['active', 'id', 'revision', 'version'] || ! is_string($row->id) || isset($states[$row->id])
                    || ! is_string($row->version) || ! preg_match('/\A(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\z/', $row->version)
                    || ! is_int($row->active) || ! in_array($row->active, [0, 1], true)
                    || ! is_string($row->revision) || ! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $row->revision)) {
                    throw new RuntimeException('installed_state_module_state_invalid');
                }
                $states[$row->id] = ['version' => $row->version, 'active' => $row->active === 1, 'revision' => $row->revision];
            }
            ksort($states, SORT_STRING);
            $modules = $snapshot->moduleIds;
            sort($modules, SORT_STRING);
            if (array_keys($states) !== $modules) {
                throw new RuntimeException('installed_state_module_inventory_mismatch');
            }
            foreach ($modules as $module) {
                if (! isset($this->readers[$module])) {
                    throw new RuntimeException('installed_state_reader_missing');
                }
            }
            $scopes = $snapshot->scopes;
            usort($scopes, fn ($a, $b) => strcmp($a->key(), $b->key()));
            $extensions = [];
            foreach ($modules as $module) {
                $configuration = [];
                $rights = [];
                foreach ($scopes as $scope) {
                    $state = $this->readers[$module]->read($scope);
                    $keys = array_keys($state);
                    sort($keys, SORT_STRING);
                    if ($keys !== ['configuration_sha256', 'rights_sha256']) {
                        throw new RuntimeException('installed_state_reader_result_invalid');
                    }
                    foreach ($state as $digest) {
                        if (! $this->validDigest($digest)) {
                            throw new RuntimeException('installed_state_reader_result_invalid');
                        }
                    }
                    $configuration[] = ['scope' => $scope->toArray(), 'sha256' => $state['configuration_sha256']];
                    $rights[] = ['scope' => $scope->toArray(), 'sha256' => $state['rights_sha256']];
                }
                $extensions[$module] = [...$states[$module],
                    'configuration_sha256' => $this->digest(['schema' => 'aiblue.extension-state-aggregate.v1', 'installation_id' => $snapshot->installationId, 'module_id' => $module, 'kind' => 'configuration', 'scopes' => $configuration]),
                    'rights_sha256' => $this->digest(['schema' => 'aiblue.extension-state-aggregate.v1', 'installation_id' => $snapshot->installationId, 'module_id' => $module, 'kind' => 'rights', 'scopes' => $rights]),
                ];
            }
            $core = app(PrivateRuntimePackage::class)->preservationInventory($root);
            $targets = app(ModuleRights::class)->preservationTargets($root);
            $authority->assertActiveScope($root);
            $result = ['schema' => 'aiblue.community-installed-state.v2', 'installation_id' => $snapshot->installationId,
                'core_packages' => (object) $core['packages'], 'extensions' => (object) $extensions,
                'preservation_targets' => $this->preservationTargets([...$targets, ...$core['preservation_targets']]),
            ];
        });
        if ($calls !== 1 || $result === null) {
            throw new RuntimeException('installed_state_snapshot_missing');
        }

        return $result;
    }

    /**
     * @param list<mixed> $targets
     * @return list<array{container_path:string,kind:string,purpose:string}> */
    private function preservationTargets(array $targets): array
    {
        $result = [];
        $kinds = [];
        foreach ($targets as $target) {
            $keys = is_array($target) ? array_keys($target) : [];
            sort($keys, SORT_STRING);
            if ($keys !== ['container_path', 'kind', 'purpose'] || ! is_string($target['container_path'])
                || ! str_starts_with($target['container_path'], '/') || str_contains($target['container_path'], "\0")
                || realpath($target['container_path']) !== $target['container_path'] || is_link($target['container_path'])
                || ! in_array($target['kind'], ['file', 'directory'], true)
                || ! in_array($target['purpose'], ['private-core-state', 'module-rights', 'application-config-cache'], true)
                || ($target['kind'] === 'directory' ? ! is_dir($target['container_path']) : ! is_file($target['container_path']))) {
                throw new RuntimeException('installed_state_preservation_target_invalid');
            }
            $path = $target['container_path'];
            if (isset($kinds[$path]) && $kinds[$path] !== $target['kind']) {
                throw new RuntimeException('installed_state_preservation_target_invalid');
            }
            $kinds[$path] = $target['kind'];
            $value = ['container_path' => $path, 'kind' => $target['kind'], 'purpose' => $target['purpose']];
            $result[json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)] = $value;
        }
        ksort($result, SORT_STRING);

        return array_values($result);
    }

    /**
     * @param array<mixed> $value */
    private function digest(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
