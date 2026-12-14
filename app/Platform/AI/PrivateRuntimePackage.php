<?php

namespace App\Platform\AI;

use App\Platform\Modules\InstalledState\InstalledStateScope;
use App\Platform\Modules\InstalledState\PostgresInstalledStateScopeAuthority;

/** Data-only private package. No executable entrypoints, URL loading, uploads or fallback kernel. */
final class PrivateRuntimePackage
{
    /**
     * Read metadata only inside the existing admitted snapshot. Never evaluate a Core
     * grant, call an engine or expose the instruction string returned by load().
     *
     * @return array{packages:array<string,string>,preservation_targets:list<array{container_path:string,kind:string,purpose:string}>}
     */
    public function preservationInventory(InstalledStateScope $scope): array
    {
        $authority = app(PostgresInstalledStateScopeAuthority::class);
        $authority->assertActiveScope($scope);
        if ($scope->tenantId !== null) {
            throw new \RuntimeException('installed_state_installation_scope_required');
        }
        $targets = [];
        foreach (['private_packages_path' => 'directory', 'owner_evaluation_proof_path' => 'file', 'core_pilot_authorization_path' => 'file', 'core_license_directory' => 'directory', 'core_premium_grant_path' => 'file', 'core_auto_policy_path' => 'file'] as $key => $kind) {
            $configured = config('ai.'.$key);
            // The official installer/.env template use '' for an unconfigured optional path.
            if ($configured !== null && $configured !== '') {
                $target = $this->preservationTarget($configured, $kind);
                $targets[$target['container_path']] = $target;
            }
        }
        $packages = [];
        $configuredRoot = config('ai.private_packages_path');
        if ($configuredRoot !== null && $configuredRoot !== '') {
            $root = $this->preservationTarget($configuredRoot, 'directory')['container_path'];
            $base = realpath(base_path());
            if (! $base || str_starts_with($root.'/', $base.'/')) {
                throw new \RuntimeException('installed_state_core_storage_invalid');
            }
            $entries = @scandir($root);
            if (! is_array($entries)) {
                throw new \RuntimeException('installed_state_core_storage_invalid');
            }
            foreach ($entries as $id) {
                if ($id === '.' || $id === '..') {
                    continue;
                }
                $path = $root.'/'.$id;
                if (is_link($path)) {
                    throw new \RuntimeException('installed_state_core_storage_invalid');
                }
                $canonical = realpath($path);
                // An explicitly configured state file/directory can be colocated. Its
                // whole root is still preserved; unknown entries are not silently skipped.
                if ($canonical !== false && isset($targets[$canonical]) && $canonical !== $root) {
                    continue;
                }
                if (! is_dir($path) || ! preg_match('/\A[a-zA-Z0-9._-]{1,100}\z/', $id) || count($packages) >= 256) {
                    throw new \RuntimeException('installed_state_core_inventory_invalid');
                }
                $loaded = $this->load($id);
                unset($loaded['instructions']);
                $metadata = $loaded['metadata'];
                unset($loaded);
                $version = $metadata['version'] ?? null;
                $digest = $metadata['sha256'] ?? null;
                if (! is_string($version) || $version === '' || str_contains($version, '@') || ! is_string($digest)
                    || ! preg_match('/\A[a-f0-9]{64}\z/', $digest)) {
                    throw new \RuntimeException('installed_state_core_inventory_invalid');
                }
                $key = $id.'@'.$version;
                if (! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._@+-]{0,127}\z/', $key) || isset($packages[$key])) {
                    throw new \RuntimeException('installed_state_core_inventory_invalid');
                }
                $packages[$key] = $digest;
            }
            if ($entries !== @scandir($root)) {
                throw new \RuntimeException('installed_state_core_inventory_changed');
            }
        }
        ksort($packages, SORT_STRING);
        ksort($targets, SORT_STRING);
        $authority->assertActiveScope($scope);

        return ['packages' => $packages, 'preservation_targets' => array_values($targets)];
    }

    /** @return array{container_path:string,kind:string,purpose:string} */
    private function preservationTarget(mixed $configured, string $kind): array
    {
        if (! is_string($configured) || ! str_starts_with($configured, '/') || str_contains($configured, "\0") || is_link($configured)) {
            throw new \RuntimeException('installed_state_core_storage_invalid');
        }
        $path = realpath($configured);
        if ($path === false || ! is_readable($path) || ($kind === 'directory' ? ! is_dir($path) : ! is_file($path))) {
            throw new \RuntimeException('installed_state_core_storage_invalid');
        }

        return ['container_path' => $path, 'kind' => $kind, 'purpose' => 'private-core-state'];
    }

    /** @return array{metadata: array<string, mixed>, instructions: string} */
    public function load(string $id): array
    {
        abort_unless(preg_match('/\A[a-zA-Z0-9._-]{1,100}\z/', $id) === 1, 422, 'core_package_invalid');
        $root = config('ai.private_packages_path');
        $root = is_string($root) ? realpath($root) : false;
        abort_unless($root && ! str_starts_with($root.'/', realpath(base_path()).'/'), 422, 'core_private_storage_unavailable');
        $dir = realpath($root.'/'.$id);
        abort_unless($dir && str_starts_with($dir.'/', $root.'/') && ! is_link($root.'/'.$id), 422, 'core_package_unavailable');
        $manifestPath = $dir.'/manifest.json';
        $candidatePath = $dir.'/runtime-candidate.md';
        abort_unless(is_file($manifestPath) && ! is_link($manifestPath) && filesize($manifestPath) < 16000 && is_file($candidatePath) && ! is_link($candidatePath) && filesize($candidatePath) <= 160000, 422, 'core_package_unavailable');
        $rawManifest = file_get_contents($manifestPath);
        abort_unless(is_string($rawManifest), 422, 'core_package_unavailable');
        $manifest = Scope::decode($rawManifest);
        abort_unless(($manifest['schema_version'] ?? null) === 1 && ($manifest['id'] ?? null) === $id && in_array([($manifest['activation'] ?? null), ($manifest['release_status'] ?? null)], [['evaluation', 'evaluation_candidate'], ['licensed', 'licensed_release']], true) && is_string($manifest['version'] ?? null) && is_string($manifest['sha256'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $manifest['sha256']) && is_int($manifest['bytes'] ?? null), 422, 'core_package_manifest_invalid');
        $text = file_get_contents($candidatePath);
        abort_unless(is_string($text), 422, 'core_package_unavailable');
        abort_unless(strlen($text) === $manifest['bytes'] && hash_equals($manifest['sha256'], hash('sha256', $text)), 422, 'core_package_integrity_failed');

        return ['metadata' => array_intersect_key($manifest, array_flip(['id', 'version', 'sha256', 'bytes', 'activation', 'release_status', 'source_sha256'])), 'instructions' => $text];
    }
}
