<?php

namespace App\Platform\Modules;

use App\Platform\AI\ProjectAccess;
use App\Platform\AI\Scope;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Identity\ManagementEvents;
use App\Platform\Modules\InstalledState\InstalledStateScope;
use App\Platform\Modules\InstalledState\PostgresInstalledStateScopeAuthority;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Verifies owner-supplied module rights. Never creates Core or commercial rights. */
final class ModuleRights
{
    /**
     * Observe persisted rights without verifying eligibility, issuing or changing a proof.
     * Called only by the local updater within its admitted complete read-only snapshot.
     * A shared private host-rights store is conservatively preserved as a whole; tenant
     * rows remain product/scope specific. Nothing except the final digest leaves here.
     */
    public function preservationFingerprint(string $id, InstalledStateScope $scope): string
    {
        $authority = app(PostgresInstalledStateScopeAuthority::class);
        $authority->assertActiveScope($scope);
        if (! preg_match('/\A[a-z][a-z0-9]*(?:[._-][a-z0-9]+)+\z/', $id) || strlen($id) > 128) {
            throw new \RuntimeException('installed_state_module_invalid');
        }
        $connection = $authority->readConnection();
        $licenses = [];
        $assignments = [];
        if ($scope->tenantId !== null) {
            $licenses = $connection->table('tenant_module_licenses')
                ->where(['tenant_id' => $scope->tenantId, 'product' => $id])
                ->orderBy('grant_id')->get(['tenant_id', 'product', 'order_id', 'grant_id', 'envelope'])
                ->map(static fn ($row) => [
                    'tenant_id' => $row->tenant_id, 'product' => $row->product,
                    'order_id' => $row->order_id, 'grant_id' => $row->grant_id,
                    'envelope_sha256' => hash('sha256', $row->envelope),
                ])->all();
            $query = $connection->table('tenant_module_assignments as a')
                ->join('tenant_module_licenses as l', function ($join): void {
                    $join->on('l.tenant_id', '=', 'a.tenant_id')->on('l.grant_id', '=', 'a.grant_id');
                })->where(['a.tenant_id' => $scope->tenantId, 'l.product' => $id]);
            if ($scope->workspaceId !== null) {
                $query->where('a.workspace_id', $scope->workspaceId);
            }
            if ($scope->projectId !== null) {
                $query->where(fn ($q) => $q->whereNull('a.project_id')->orWhere('a.project_id', $scope->projectId));
            }
            $assignments = $query->orderBy('a.grant_id')->orderBy('a.workspace_id')->orderBy('a.project_id')
                ->get(['a.tenant_id', 'a.grant_id', 'a.workspace_id', 'a.project_id'])
                ->map(static fn ($row) => (array) $row)->all();
        }
        $files = $scope->tenantId === null ? $this->preservationFiles($id) : null;
        $authority->assertActiveScope($scope);

        return hash('sha256', json_encode([
            'schema' => 'aiblue.module-rights-preservation.v1', 'module_id' => $id,
            'scope' => $scope->toArray(), 'host_rights' => $files,
            'tenant_licenses' => $licenses, 'tenant_assignments' => $assignments,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Private host pipe metadata only. The host must map every target to its own
     * authenticated mount cohort before backup; this method grants no host path access.
     *
     * @return list<array{container_path:string,kind:string,purpose:string}>
     */
    public function preservationTargets(InstalledStateScope $scope): array
    {
        $authority = app(PostgresInstalledStateScopeAuthority::class);
        $authority->assertActiveScope($scope);
        if ($scope->tenantId !== null) {
            throw new \RuntimeException('installed_state_installation_scope_required');
        }
        $targets = [];
        $paths = config('official_modules.rights', []);
        if (! is_array($paths)) {
            throw new \RuntimeException('installed_state_rights_storage_invalid');
        }
        foreach ($paths as $id => $path) {
            if (! is_string($id) || ! preg_match('/\A[a-z][a-z0-9]*(?:[._-][a-z0-9]+)+\z/', $id)) {
                throw new \RuntimeException('installed_state_module_invalid');
            }
            if ($path !== null) {
                $this->preservationFile($path);
                $canonical = $this->preservationTargetPath($path);
                $target = ['container_path' => $canonical, 'kind' => 'file', 'purpose' => 'module-rights'];
                $targets[$target['container_path']] = $target;
            }
        }
        $directory = config('official_modules.rights_directory');
        if ($directory !== null) {
            // Same current-store checks as the digest. Recovery covers the WHOLE
            // directory, including retained history and revocations.
            $this->preservationFiles('official.inventory');
            $path = $this->preservationTargetPath($directory);
            $targets[$path] = ['container_path' => $path, 'kind' => 'directory', 'purpose' => 'module-rights'];
        }
        $cache = app()->getCachedConfigPath();
        if (! str_starts_with($cache, '/') || str_contains($cache, "\0")
            || ! is_dir(dirname($cache)) || ! is_readable(dirname($cache))) {
            throw new \RuntimeException('installed_state_configuration_cache_unavailable');
        }
        if (is_link($cache)) {
            throw new \RuntimeException('installed_state_configuration_cache_invalid');
        }
        if (file_exists($cache)) {
            $info = @lstat($cache);
            $path = $this->preservationTargetPath($cache, 'installed_state_configuration_cache_invalid');
            $cacheRoot = $this->preservationTargetPath(app()->bootstrapPath('cache'), 'installed_state_configuration_cache_invalid');
            if (! is_array($info) || ($info['mode'] & 0170000) !== 0100000 || ! is_readable($cache)
                || ! str_starts_with($path, $cacheRoot.'/')) {
                throw new \RuntimeException('installed_state_configuration_cache_invalid');
            }
            $targets[$path] = ['container_path' => $path, 'kind' => 'file', 'purpose' => 'application-config-cache'];
        }
        ksort($targets, SORT_STRING);
        $authority->assertActiveScope($scope);

        return array_values($targets);
    }

    private function preservationTargetPath(string $path, string $error = 'installed_state_rights_storage_invalid'): string
    {
        $canonical = realpath($path);
        if ($canonical === false) {
            throw new \RuntimeException($error);
        }

        return $canonical;
    }

    /** @return array<string,mixed> No proof contents, eligibility evaluation or public paths. */
    private function preservationFiles(string $id): array
    {
        $configured = config('official_modules.rights', [])[$id] ?? null;
        $external = $configured === null ? null : $this->preservationFile($configured);
        $directory = config('official_modules.rights_directory');
        if ($directory === null) {
            return ['configured' => $external, 'shared_store' => null];
        }
        $root = is_string($directory) ? realpath($directory) : false;
        if (! $root || ! is_dir($root) || is_link($directory) || (fileperms($root) & 0077) !== 0
            || str_starts_with($root.'/', realpath(base_path()).'/')) {
            throw new \RuntimeException('installed_state_rights_storage_invalid');
        }
        // Repeat the bounded read: concurrent imports/revocations must not be silently
        // accepted as a stable store. The host also holds the installation update lock.
        $before = $this->preservationDirectory($root);
        $after = $this->preservationDirectory($root);
        if ($before !== $after) {
            throw new \RuntimeException('installed_state_rights_changed');
        }

        return ['configured' => $external, 'shared_store' => $before];
    }

    private function countPreservationEntry(int &$count): void
    {
        if (++$count > 4096) {
            throw new \RuntimeException('installed_state_rights_storage_invalid');
        }
    }

    /** @return array<string,array{bytes:int,sha256:string}> */
    private function preservationDirectory(string $root): array
    {
        $result = [];
        $count = 0;
        foreach (new \FilesystemIterator($root, \FilesystemIterator::SKIP_DOTS) as $file) {
            /** @var \SplFileInfo $file CURRENT_AS_FILEINFO is the iterator default. */
            $this->countPreservationEntry($count);
            if ($file->isLink()) {
                throw new \RuntimeException('installed_state_rights_storage_invalid');
            }
            $name = $file->getFilename();
            if ($name === 'history' && $file->isDir()) {
                // Historical audit/objects are preserved by the existing data backup.
                continue;
            }
            if ($name === 'revocations' && $file->isDir()) {
                if ((fileperms($file->getPathname()) & 0077) !== 0) {
                    throw new \RuntimeException('installed_state_rights_storage_invalid');
                }
                foreach (new \FilesystemIterator($file->getPathname(), \FilesystemIterator::SKIP_DOTS) as $revocation) {
                    /** @var \SplFileInfo $revocation CURRENT_AS_FILEINFO is the iterator default. */
                    $this->countPreservationEntry($count);
                    if (! preg_match('/\A[0-9a-f-]{36}\.json\z/', $revocation->getFilename())) {
                        throw new \RuntimeException('installed_state_rights_storage_invalid');
                    }
                    $result['revocations/'.$revocation->getFilename()] = $this->preservationFile($revocation->getPathname());
                }

                continue;
            }
            if (preg_match('/\A[0-9a-f]{64}\.json\.lock\z/', $name) && $file->isFile()) {
                continue;
            }
            if (! preg_match('/\A[0-9a-f]{64}\.json\z/', $name)) {
                throw new \RuntimeException('installed_state_rights_storage_invalid');
            }
            $result[$name] = $this->preservationFile($file->getPathname());
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    /** @return array{bytes:int,sha256:string} */
    private function preservationFile(mixed $path): array
    {
        $real = is_string($path) ? realpath($path) : false;
        if (! $real || is_link($path) || ! is_file($real) || (fileperms($real) & 0077) !== 0
            || str_starts_with($real.'/', realpath(base_path()).'/')) {
            throw new \RuntimeException('installed_state_rights_storage_invalid');
        }
        $handle = @fopen($real, 'rb');
        if (! is_resource($handle)) {
            throw new \RuntimeException('installed_state_rights_unreadable');
        }
        try {
            $before = fstat($handle);
            $bytes = stream_get_contents($handle, 65537);
            $after = fstat($handle);
            clearstatcache(true, $path);
            $current = lstat($path);
            if (! is_array($before) || ! is_array($after) || ! is_array($current)
                || ! is_string($bytes) || strlen($bytes) > 65536 || strlen($bytes) !== $before['size']
                || array_intersect_key($before, array_flip(['dev', 'ino', 'mode', 'uid', 'gid', 'size', 'mtime', 'ctime'])) !== array_intersect_key($after, array_flip(['dev', 'ino', 'mode', 'uid', 'gid', 'size', 'mtime', 'ctime']))
                || $before['ino'] !== $current['ino'] || $before['dev'] !== $current['dev']
                || ($current['mode'] & 0170000) !== 0100000) {
                throw new \RuntimeException('installed_state_rights_changed');
            }

            return ['bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        } finally {
            fclose($handle);
        }
    }

    public function assertAllowed(string $id, string $version, ?string $workspace = null, ?string $project = null): void
    {
        $this->metadata($id, $version, $workspace, $project);
    }

    /** @return array{expires_at:int|null,not_before:int,installation_id:string,versions:array<mixed>,updates_until?:int} */
    public function metadata(string $id, string $version, ?string $workspace = null, ?string $project = null): array
    {
        $licenses = app(TenantModuleLicenses::class);
        $g = $licenses->assigned($id, $version, $workspace, $project);
        if ($g === null) {
            // A tenant purchase has its own lifecycle. Its revoked/unassigned
            // state must not be rescued by an unrelated historical host proof.
            abort_if($id === BillingPurchase::PRODUCT && $workspace !== null && $licenses->hasPurchase($id),
                403, 'tenant_module_license_inactive_or_unassigned');
            $g = $this->storedGrant($id, $version, $workspace, $project);
        }

        return ['expires_at' => $g['expires_at'], 'not_before' => $g['not_before'], 'installation_id' => $g['installation_id'], 'versions' => $g['versions'],
            ...(isset($g['updates_until']) ? ['updates_until' => $g['updates_until']] : [])];
    }

    /** @return array<string,mixed> */
    private function storedGrant(string $id, ?string $version, ?string $workspace, ?string $project): array
    {
        $path = config('official_modules.rights', [])[$id] ?? null;
        $directory = config('official_modules.rights_directory');
        if (is_string($directory) && is_file($directory.'/'.hash('sha256', $id).'.json')) {
            $path = $directory.'/'.hash('sha256', $id).'.json';
        }
        $real = is_string($path) ? realpath($path) : false;
        abort_unless($real && ! is_link($path) && ! str_starts_with($real, realpath(base_path()).'/') && is_file($real) && filesize($real) <= 65536, 403, 'module_license_required');
        $raw = file_get_contents($real);
        abort_unless(is_string($raw), 403, 'module_license_unreadable');
        if ($version === null) {
            // The local updater must verify the original licensed version, not
            // substitute the target version into the immutable purchase proof.
            $original = $this->verifiedPayload($raw);
            $version = $original['versions'][0] ?? null;
            abort_unless($id === BillingPurchase::PRODUCT && is_string($version)
                && preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version), 403, 'module_license_scope_invalid');
        }
        $g = $this->verify($raw, $id, $version, $workspace, $project);
        $this->assertNotRevoked($g);

        return $g;
    }

    /** @return array<string,mixed> */
    public function verifiedPayload(string $raw): array
    {
        abort_unless(strlen($raw) <= 65536, 422, 'module_license_invalid');
        $key = base64_decode((string) config('official_modules.issuer_key'), true);
        abort_unless(is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && hash_equals((string) config('official_modules.issuer_sha256'), hash('sha256', $key)), 403, 'module_license_issuer_required');
        try {
            $envelope = Scope::decode($raw);
        } catch (\JsonException|\TypeError) {
            abort(403, 'module_license_invalid');
        }
        abort_unless(is_string($envelope['payload'] ?? null) && is_string($envelope['signature'] ?? null), 403, 'module_license_invalid');
        $payload = base64_decode($envelope['payload'], true);
        $signature = base64_decode($envelope['signature'], true);
        abort_unless(is_string($payload) && is_string($signature) && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES && sodium_crypto_sign_verify_detached($signature, $payload, $key), 403, 'module_license_invalid');
        try {
            return Scope::decode($payload);
        } catch (\JsonException|\TypeError) {
            abort(403, 'module_license_invalid');
        }
    }

    /** @return array<string,mixed> */
    private function verify(string $raw, string $id, string $version, ?string $workspace, ?string $project, bool $revocation = false): array
    {
        $g = $this->verifiedPayload($raw);
        $schema = $g['schema_version'] ?? null;
        $fields = ['schema_version', 'product', 'module_id', 'installation_id', 'versions', 'not_before', 'expires_at', 'revoked'];
        $lifetime = $schema === 3;
        if ($lifetime) {
            abort_unless(is_string($g['grant_id'] ?? null) && Str::isUuid($g['grant_id']), 403, 'module_license_scope_invalid');
            $fields[] = 'grant_id';
            if ($id === BillingPurchase::PRODUCT) {
                abort_unless(preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version) === 1 && ($g['versions'] ?? null) === [$version]
                    && is_int($g['not_before'] ?? null) && is_int($g['updates_until'] ?? null)
                    && $g['updates_until'] === BillingPurchase::updatesUntil($g['not_before']), 403, 'module_license_scope_invalid');
                $fields[] = 'updates_until';
            } elseif ($id === CounselPurchase::PRODUCT) {
                $fields = [...$fields, 'purchased_at', 'support_until', 'updates_until', 'license_revision', 'scope'];
                abort_unless(preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version) === 1 && ($g['versions'] ?? null) === [$version]
                    && is_int($g['purchased_at'] ?? null) && $g['purchased_at'] > 0 && $g['purchased_at'] <= time()
                    && is_int($g['not_before'] ?? null) && $g['purchased_at'] <= $g['not_before']
                    && is_int($g['license_revision'] ?? null) && $g['license_revision'] > 0
                    && ($g['support_until'] ?? null) === CounselPurchase::until($g['purchased_at'])
                    && ($g['updates_until'] ?? null) === CounselPurchase::until($g['purchased_at']), 403, 'module_license_scope_invalid');
            } else {
                $product = LifetimeModuleProducts::PRODUCTS[$id] ?? null;
                abort_unless($product !== null && ($g['versions'] ?? null) === [$product['version']], 403, 'module_license_scope_invalid');
                if ($id === LifetimeModuleProducts::CALENDAR) {
                    $fields[] = 'scope';
                }
            }
        }
        if ($schema === 2) {
            $fields[] = 'scope';
            if (array_key_exists('grant_id', $g)) {
                abort_unless(is_string($g['grant_id']) && Str::isUuid($g['grant_id']), 403, 'module_license_scope_invalid');
                $fields[] = 'grant_id';
            }
        }
        abort_unless(count($g) === count($fields) && array_diff(array_keys($g), $fields) === [] && in_array($schema, [1, 2, 3], true) && ($g['product'] ?? null) === 'official-module' && ($g['module_id'] ?? null) === $id && is_string(config('ai.installation_id')) && config('ai.installation_id') !== '' && ($g['installation_id'] ?? null) === config('ai.installation_id') && is_array($g['versions'] ?? null) && in_array($version, $g['versions'], true) && ($g['revoked'] ?? null) === $revocation && is_int($g['not_before'] ?? null) && ($lifetime ? array_key_exists('expires_at', $g) && $g['expires_at'] === null : is_int($g['expires_at'] ?? null)) && ($revocation ? isset($g['grant_id']) : ($g['not_before'] <= time() && ($lifetime || $g['expires_at'] > time()))), 403, 'module_license_scope_invalid');
        if ($schema === 2 || ($lifetime && in_array($id, [LifetimeModuleProducts::CALENDAR, CounselPurchase::PRODUCT], true))) {
            $scope = $g['scope'];
            abort_unless(is_array($scope) && count($scope) === 3 && array_diff(array_keys($scope), ['tenant_ids', 'workspace_ids', 'project_ids']) === [] && is_array($scope['tenant_ids']) && is_array($scope['workspace_ids']) && is_array($scope['project_ids']), 403, 'module_license_scope_invalid');
            $installationBilling = $id === 'official.billing' && isset($g['grant_id'])
                && $scope['tenant_ids'] === [] && $scope['workspace_ids'] === [] && $scope['project_ids'] === [];
            abort_unless($installationBilling || ($workspace !== null && $project !== null && in_array(app(TenantContext::class)->tenantId(), $scope['tenant_ids'], true) && in_array($workspace, $scope['workspace_ids'], true) && in_array($project, $scope['project_ids'], true)), 403, 'module_license_outside_scope');
        }

        return $g;
    }

    public function importBillingMaintenance(string $raw, string $workspace, string $project): void
    {
        AuthenticationSettings::authorize();
        $product = BillingPurchase::PRODUCT;
        app(ProjectAccess::class)->authorizeManage($workspace, $project);
        $base = $this->storedGrant($product, ModuleMetadata::BILLING_VERSION, $workspace, $project);
        $renewal = $this->verifiedBillingMaintenance($raw, $base);

        $actor = (int) auth()->id();
        $tenant = app(TenantContext::class)->tenantId();
        $digest = hash('sha256', $raw);
        $id = $renewal['renewal_id'];
        $period = ['starts_at' => $renewal['starts_at'], 'expires_at' => $renewal['expires_at']];
        $audit = ['grant_id' => $base['grant_id'], 'renewal_id' => $id, ...$period, 'proof_sha256' => $digest];
        app(ModuleProofFiles::class)->store('billing-maintenance:'.$base['grant_id'].':'.$id, $raw,
            [...$audit, 'actor_id' => $actor, 'tenant_id' => $tenant, 'workspace_id' => $workspace, 'recorded_at' => now()->toIso8601String()],
            function () use ($actor, $audit, $tenant, $workspace, $id): void {
                ManagementEvents::record('billing.maintenance.imported.v1', $actor, $audit, $tenant, $workspace, 'billing-maintenance:'.$id);
            },
            preserveExisting: true);
    }

    public function importCounselMaintenance(string $raw, string $version, string $workspace, string $project): void
    {
        AuthenticationSettings::authorize();
        app(ProjectAccess::class)->authorizeManage($workspace, $project);
        $base = $this->storedGrant(CounselPurchase::PRODUCT, $version, $workspace, $project);
        $renewal = $this->verifiedCounselMaintenance($raw, $base);
        $tenant = app(TenantContext::class)->tenantId();
        $actor = (int) auth()->id();
        $id = $renewal['renewal_id'];
        $audit = ['grant_id' => $base['grant_id'], 'renewal_id' => $id, 'support_until' => $renewal['support_until'],
            'updates_until' => $renewal['updates_until'], 'proof_sha256' => hash('sha256', $raw)];
        app(ModuleProofFiles::class)->store('counsel-maintenance:'.$base['grant_id'].':'.$id, $raw,
            [...$audit, 'actor_id' => $actor, 'tenant_id' => $tenant, 'workspace_id' => $workspace, 'project_id' => $project, 'recorded_at' => now()->toIso8601String()],
            function () use ($actor, $audit, $tenant, $workspace, $id): void {
                ManagementEvents::record('counsel.maintenance.imported.v1', $actor, $audit, $tenant, $workspace, 'counsel-maintenance:'.$id);
            }, preserveExisting: true);
    }

    /** Safe readback for the existing scoped operator catalog.
     * @return array{purchased_at:int,support_until:int,updates_until:int,support_active:bool,updates_active:bool}|null
     */
    public function counselCoverage(string $version, string $workspace, string $project): ?array
    {
        $base = $this->storedGrant(CounselPurchase::PRODUCT, $version, $workspace, $project);
        if ($base['schema_version'] !== 3) {
            return null;
        }

        $support = $base['support_until'];
        $updates = $base['updates_until'];
        $windows = $this->maintenanceProofs('counsel-maintenance:'.$base['grant_id'].':', fn (string $raw) => $this->verifiedCounselMaintenance($raw, $base));
        foreach ($windows as $window) {
            $support = max($support, $window['support_until']);
            $updates = max($updates, $window['updates_until']);
        }
        $this->assertNotRevoked($base);
        $now = time();

        return ['purchased_at' => $base['purchased_at'], 'support_until' => $support, 'updates_until' => $updates,
            'support_active' => $support > $now, 'updates_active' => $updates > $now];
    }

    /** Commerce coverage only. Distribution still verifies the signed candidate, exact edge, host and Core. */
    public function assertCounselUpdateCoverage(string $installedVersion, string $workspace, string $project, int $publishedAt): void
    {
        $coverage = $this->counselCoverage($installedVersion, $workspace, $project);
        abort_unless($coverage !== null && $coverage['updates_active'] && $publishedAt > 0
            && $publishedAt <= time(), 403, 'counsel_update_outside_coverage');
    }

    /** @param array<string,mixed> $base
     * @return array<string,mixed>
     */
    private function verifiedCounselMaintenance(string $raw, array $base): array
    {
        abort_unless($base['schema_version'] === 3, 403, 'counsel_lifetime_purchase_required');
        $renewal = $this->verifiedPayload($raw);
        $fields = ['schema_version', 'product', 'installation_id', 'grant_id', 'renewal_id', 'paid_at',
            'previous_support_until', 'previous_updates_until', 'support_until', 'updates_until'];
        abort_unless(count($renewal) === count($fields) && array_diff(array_keys($renewal), $fields) === []
            && ($renewal['schema_version'] ?? null) === 1 && ($renewal['product'] ?? null) === CounselPurchase::MAINTENANCE
            && ($renewal['installation_id'] ?? null) === $base['installation_id'] && ($renewal['grant_id'] ?? null) === $base['grant_id']
            && is_string($renewal['renewal_id'] ?? null) && Str::isUuid($renewal['renewal_id'])
            && is_int($renewal['paid_at'] ?? null) && $renewal['paid_at'] >= $base['purchased_at'] && $renewal['paid_at'] <= time(),
            403, 'counsel_maintenance_scope_invalid');
        foreach (['support_until', 'updates_until'] as $field) {
            $previous = $renewal['previous_'.$field];
            abort_unless(is_int($previous) && $previous >= $base[$field]
                && $renewal[$field] === CounselPurchase::until(max($renewal['paid_at'], $previous)),
                403, 'counsel_maintenance_period_invalid');
        }

        return $renewal;
    }

    /** Read the exact imported manual CASTIA grant in the verified actor context. Never import or issue.
     * @param array{tenant_ids:list<string>,workspace_ids:list<string>,project_ids:list<string>} $approvedScope */
    public function assertCastiaFirstDeliveryGrant(string $workspace, string $project, string $grantId, int $notBefore, int $expiresAt, array $approvedScope): void
    {
        $this->assertScopedFirstDeliveryGrant(CastiaFirstDeliveryEligibility::PRODUCT, CastiaFirstDeliveryEligibility::VERSION,
            $workspace, $project, $grantId, $notBefore, $expiresAt, $approvedScope);
    }

    /** @param array<array-key, mixed> $approvedScope */
    public function assertScopedFirstDeliveryGrant(
        string $sku,
        string $version,
        string $workspace,
        string $project,
        string $grantId,
        int $notBefore,
        int $expiresAt,
        array $approvedScope,
    ): void {
        $right = $this->storedGrant($sku, $version, $workspace, $project);
        $scope = $right['scope'] ?? null;
        abort_unless($right['schema_version'] === 2 && ($right['grant_id'] ?? null) === $grantId
            && ($sku !== CastiaFirstDeliveryEligibility::PRODUCT || $right['versions'] === [$version])
            && $right['not_before'] === $notBefore && $right['expires_at'] === $expiresAt
            && is_array($scope) && $scope === $approvedScope && $scope['tenant_ids'] === [app(TenantContext::class)->tenantId()]
            && $scope['workspace_ids'] === [$workspace] && array_is_list($scope['project_ids'])
            && count($scope['project_ids']) <= 32 && in_array($project, $scope['project_ids'], true),
            403, 'extension_first_delivery_grant_invalid');
        foreach ($scope['project_ids'] as $id) {
            abort_unless(is_string($id) && Str::isUuid($id), 403, 'extension_first_delivery_grant_invalid');
        }
    }

    /** Read the original host right for first delivery. Maintenance and paid orders are independent. */
    public function assertBillingFirstDeliveryGrant(string $grantId, int $notBefore, ?int $expiresAt): void
    {
        $version = ModuleMetadata::BILLING_VERSION;
        $right = $this->storedGrant(BillingPurchase::PRODUCT, $version, null, null);
        abort_unless(($right['grant_id'] ?? null) === $grantId && $right['versions'] === [$version]
            && $right['not_before'] === $notBefore && $right['expires_at'] === $expiresAt,
            403, 'billing_first_delivery_grant_invalid');
    }

    /** Local, read-only updater contract. Never changes a proof or runtime rights.
     * @return array{grant:array<string,mixed>,maintenance:list<array<string,mixed>>}
     */
    public function billingUpdateEvidence(): array
    {
        $base = $this->storedGrant(BillingPurchase::PRODUCT, null, null, null);
        $windows = $base['schema_version'] === 3
            ? $this->maintenanceProofs('billing-maintenance:'.$base['grant_id'].':', fn (string $raw) => $this->verifiedBillingMaintenance($raw, $base))
            : [];
        $this->assertNotRevoked($base);

        return ['grant' => $base, 'maintenance' => $windows];
    }

    /** @param callable(string):array<string,mixed> $verify
     * @return list<array<string,mixed>>
     */
    private function maintenanceProofs(string $keyPrefix, callable $verify): array
    {
        $directory = config('official_modules.rights_directory');
        if ($directory === null) {
            return [];
        }
        $windows = [];
        $root = is_string($directory) ? realpath($directory) : false;
        abort_unless($root && is_dir($root) && ! is_link($directory)
            && ! str_starts_with($root.'/', realpath(base_path()).'/') && (fileperms($root) & 0077) === 0,
            503, 'module_private_rights_storage_required');
        $count = 0;
        foreach (new \FilesystemIterator($root, \FilesystemIterator::SKIP_DOTS) as $file) {
            abort_if(++$count > 4096, 503, 'billing_maintenance_inventory_limit');
            // No recursion into history, no aliases, no unbounded input reads.
            if (! $file instanceof \SplFileInfo || $file->isLink() || ! $file->isFile() || $file->getSize() > 65536
                || ! preg_match('/\A[a-f0-9]{64}\.json\z/', $file->getFilename())) {
                continue;
            }
            $raw = file_get_contents($file->getPathname(), false, null, 0, 65537);
            if (! is_string($raw) || strlen($raw) > 65536) {
                continue;
            }
            try {
                $renewal = $verify($raw);
            } catch (HttpExceptionInterface) {
                continue;
            }
            $name = hash('sha256', $keyPrefix.$renewal['renewal_id']).'.json';
            if (hash_equals($name, $file->getFilename())) {
                $windows[] = $renewal;
            }
        }

        return $windows;
    }

    /** @param array<string,mixed> $base
     * @return array<string,mixed>
     */
    private function verifiedBillingMaintenance(string $raw, array $base): array
    {
        abort_unless($base['schema_version'] === 3, 403, 'billing_purchase_required');
        $renewal = $this->verifiedPayload($raw);
        $fields = ['schema_version', 'product', 'installation_id', 'grant_id', 'renewal_id', 'paid_at', 'previous_until', 'starts_at', 'expires_at'];
        abort_unless(count($renewal) === count($fields) && array_diff(array_keys($renewal), $fields) === []
            && ($renewal['schema_version'] ?? null) === 1 && ($renewal['product'] ?? null) === 'official-billing-maintenance'
            && ($renewal['installation_id'] ?? null) === $base['installation_id'] && ($renewal['grant_id'] ?? null) === $base['grant_id']
            && is_string($renewal['renewal_id'] ?? null) && Str::isUuid($renewal['renewal_id'])
            && is_int($renewal['paid_at'] ?? null) && $renewal['paid_at'] >= $base['not_before'] && $renewal['paid_at'] <= time()
            && is_int($renewal['previous_until'] ?? null) && $renewal['previous_until'] >= $base['updates_until'], 403, 'billing_maintenance_scope_invalid');
        $period = BillingPurchase::maintenancePeriod($renewal['paid_at'], $renewal['previous_until']);
        abort_unless(($renewal['starts_at'] ?? null) === $period['starts_at'] && ($renewal['expires_at'] ?? null) === $period['expires_at'],
            403, 'billing_maintenance_period_invalid');

        return $renewal;
    }

    /** Retain the exact issued installation right through the canonical private proof store. */
    public function receiveManualBilling(string $raw, string $workspace, string $grantId, int $notBefore, ?int $expiresAt): void
    {
        AuthenticationSettings::authorize();
        $context = app(TenantContext::class);
        $context->authorizeAdmin();
        $context->authorizeWorkspace($workspace);
        $product = BillingPurchase::PRODUCT;
        $version = ModuleMetadata::BILLING_VERSION;
        $right = $this->verify($raw, $product, $version, $workspace, null);
        abort_unless(($right['grant_id'] ?? null) === $grantId && $right['versions'] === [$version]
            && $right['not_before'] === $notBefore && $right['expires_at'] === $expiresAt,
            403, 'manual_billing_grant_mismatch');
        $this->assertNotRevoked($right);
        $actor = (int) auth()->id();
        $tenant = $context->tenantId();
        $digest = hash('sha256', $raw);
        $audit = ['actor_id' => $actor, 'tenant_id' => $tenant, 'workspace_id' => $workspace,
            'project_id' => null, 'product' => $product, 'version' => $version, 'grant_id' => $grantId,
            'source' => 'central_manual', 'recorded_at' => now()->toIso8601String()];
        app(ModuleProofFiles::class)->store($product, $raw, $audit, function () use ($actor, $tenant, $workspace, $product, $version, $grantId, $digest): void {
            ManagementEvents::record('module.right.imported.v1', $actor, ['module' => $product, 'version' => $version,
                'proof_sha256' => $digest, 'grant_id' => $grantId, 'source' => 'central_manual'], $tenant, $workspace);
        }, preserveExisting: true);
    }

    /** Imports signed data only. Never installs code, expands permissions or issues a right. */
    public function import(string $raw, string $id, string $version, string $workspace, string $project, bool $purchasedLifetime = false, bool $purchasedBilling = false): void
    {
        AuthenticationSettings::authorize();
        app(ProjectAccess::class)->authorizeManage($workspace, $project);
        $grant = $this->verify($raw, $id, $version, $workspace, $project);
        abort_if($purchasedLifetime && $grant['schema_version'] !== 3, 403, 'module_lifetime_proof_required');
        abort_if($purchasedBilling && $id !== BillingPurchase::PRODUCT, 403, 'module_billing_proof_required');
        $this->assertNotRevoked($grant);
        $digest = hash('sha256', $raw);
        $audit = ['actor_id' => auth()->id(), 'tenant_id' => app(TenantContext::class)->tenantId(), 'workspace_id' => $workspace, 'project_id' => $project, 'product' => $id, 'version' => $version, 'recorded_at' => now()->toIso8601String()];
        app(ModuleProofFiles::class)->store($id, $raw, $audit, function () use ($id, $version, $digest, $workspace): void {
            ManagementEvents::record('module.right.imported.v1', (int) auth()->id(), ['module' => $id, 'version' => $version, 'proof_sha256' => $digest], app(TenantContext::class)->tenantId(), $workspace);
        }, $purchasedLifetime || $purchasedBilling || ($id === CounselPurchase::PRODUCT && $grant['schema_version'] === 3),
            beforeReplace: $id === CounselPurchase::PRODUCT ? function (string $existing): void {
                abort_if(($this->verifiedPayload($existing)['schema_version'] ?? null) === 3, 409, 'module_existing_proof_requires_review');
            } : null);
    }

    public function importRevocation(string $raw, string $id, string $version, string $workspace, string $project): void
    {
        AuthenticationSettings::authorize();
        app(ProjectAccess::class)->authorizeManage($workspace, $project);
        $grant = $this->verify($raw, $id, $version, $workspace, $project, true);
        app(ModuleProofFiles::class)->revoke($grant['grant_id'], $raw, function () use ($grant, $id, $workspace, $raw): void {
            ManagementEvents::record('module.right.revoked.v1', (int) auth()->id(), ['module' => $id, 'grant_id' => $grant['grant_id'], 'proof_sha256' => hash('sha256', $raw)], app(TenantContext::class)->tenantId(), $workspace, 'module-revocation:'.$grant['grant_id']);
        });
    }

    /** @param array<string,mixed> $grant */
    private function assertNotRevoked(array $grant): void
    {
        $directory = config('official_modules.rights_directory');
        if (isset($grant['grant_id']) && is_string($directory)) {
            $marker = $directory.'/revocations/'.$grant['grant_id'].'.json';
            abort_if(is_file($marker) || is_link($marker), 403, 'module_license_revoked');
        }
    }
}
