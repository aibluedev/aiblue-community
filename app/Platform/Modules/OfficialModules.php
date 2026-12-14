<?php

namespace App\Platform\Modules;

use App\Platform\AI\ProjectAccess;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Identity\ManagementEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Compiled official code only; never downloads, loads PHP paths or issues rights. */
final class OfficialModules
{
    /** @return array<string,mixed> */
    private function compiled(string $id): array
    {
        $module = config('official_modules.compiled', [])[$id] ?? null;
        abort_unless(is_array($module) && ($module['id'] ?? null) === $id && preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $module['version'] ?? '') === 1, 404, 'official_module_code_unavailable');

        return $module;
    }

    /** @return list<array<string,mixed>> */
    public function metadata(): array
    {
        AuthenticationSettings::authorize();

        return array_values(DB::table('official_module_states')->get(['id', 'version', 'active', 'revision'])->map(fn ($row) => (array) $row)->all());
    }

    public function install(string $id): void
    {
        AuthenticationSettings::authorize();
        $module = $this->compiled($id);
        DB::transaction(function () use ($id, $module) {
            $created = DB::table('official_module_states')->insertOrIgnore(['id' => $id, 'version' => $module['version'], 'active' => false, 'revision' => (string) Str::uuid(), 'updated_at' => now()]);
            if ($created) {
                ManagementEvents::record('module.installed.v1', null, ['module' => $id, 'version' => $module['version']]);
            }
        });
    }

    public function registerIndependentInactive(string $id, \stdClass $entry): void
    {
        abort_unless(PHP_SAPI === 'cli' && app()->isDownForMaintenance()
            && ($entry->active ?? null) === false
            && is_string($entry->revision ?? null) && Str::isUuid($entry->revision)
            && ($entry->version ?? null) === $this->compiled($id)['version'],
            409, 'independent_extension_registration_rejected');
        $connection = DB::connection('migrator');
        $password = $connection->getConfig('password');
        abort_unless($connection->getDriverName() === 'pgsql' && is_string($password) && $password !== ''
            && $connection->selectOne('SELECT current_user AS role')?->role === 'platform_migrator',
            403, 'independent_extension_registration_rejected');

        $connection->transaction(function () use ($connection, $id, $entry) {
            $connection->table('official_module_states')->insertOrIgnore([
                'id' => $id, 'version' => $entry->version, 'active' => false,
                'revision' => $entry->revision, 'updated_at' => now(),
            ]);
            $row = $connection->table('official_module_states')->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($row->active === false && $row->version === $entry->version
                && hash_equals($row->revision, $entry->revision), 409, 'independent_extension_registration_conflict');
        });
    }

    public function update(string $id, string $revision, ?string $workspace = null, ?string $project = null): void
    {
        $this->mutate($id, $revision, null, $workspace, $project);
    }

    public function activate(string $id, string $revision, ?string $workspace = null, ?string $project = null): void
    {
        $this->mutate($id, $revision, true, $workspace, $project);
    }

    public function deactivate(string $id, string $revision): void
    {
        $this->mutate($id, $revision, false);
    }

    private function mutate(string $id, string $revision, ?bool $active, ?string $workspace = null, ?string $project = null): void
    {
        AuthenticationSettings::authorize();
        $module = $this->compiled($id);
        if ($workspace !== null && $project !== null) {
            app(ProjectAccess::class)->authorizeManage($workspace, $project);
        }
        DB::transaction(function () use ($id, $revision, $active, $module, $workspace, $project) {
            $row = DB::table('official_module_states')->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_unless(hash_equals($row->revision, $revision), 409, 'official_module_state_changed');
            // Commercial activation stays closed until a separate verified module
            // right exists. A Core license is deliberately NOT such a right.
            if (($active === true || ($active === null && $row->active)) && (($module['commercial'] ?? true) || ModuleMetadata::requiresCore($module))) {
                app(ModuleRights::class)->assertAllowed($id, $module['version'], $id === BillingPurchase::PRODUCT ? null : $workspace, $id === BillingPurchase::PRODUCT ? null : $project);
            }
            if ($active === true || ($active === null && $row->active)) {
                app(ModuleDependencies::class)->assertAllowed($module, $workspace, $project);
            }
            abort_unless($active !== true || $row->version === $module['version'], 409, 'official_module_update_required');
            DB::table('official_module_states')->where('id', $id)->update(['version' => $active === null ? $module['version'] : $row->version, 'active' => $active ?? $row->active, 'revision' => (string) Str::uuid(), 'updated_at' => now()]);
            ManagementEvents::record('module.state.changed.v1', null, ['module' => $id, 'version' => $module['version'], 'active' => $active ?? $row->active]);
        });
    }

    /** Every module entry must call this; code presence is not activation. */
    public function assertActive(string $id, ?string $workspace = null, ?string $project = null): void
    {
        $module = $this->compiled($id);
        if ($id === BillingPurchase::PRODUCT && $workspace !== null && app(TenantModuleLicenses::class)->hasPurchase($id)) {
            TenantBillingLicense::assertHostReady();
            app(ModuleDependencies::class)->assertAllowed($module, $workspace, $project);
            app(ModuleRights::class)->assertAllowed($id, $module['version'], $workspace, $project);

            return;
        }
        $row = DB::table('official_module_states')->where('id', $id)->first();
        abort_unless($row && $row->active && $row->version === $module['version'], 403, 'official_module_inactive_or_unlicensed');
        app(ModuleDependencies::class)->assertAllowed($module, $workspace, $project);
        if (($module['commercial'] ?? true) || ModuleMetadata::requiresCore($module)) {
            try {
                app(ModuleRights::class)->assertAllowed($id, $module['version'], $workspace, $project);
            } catch (HttpException $failure) {
                if ($failure->getStatusCode() !== 403 || $workspace === null || $project === null
                    || ! app(HostedProSelections::class)->allows($id, $module['version'])) {
                    throw $failure;
                }
            }
        }
    }
}
