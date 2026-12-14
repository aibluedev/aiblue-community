<?php

namespace App\Platform\Modules;

use App\Platform\Identity\ManagementEvents;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Only the central issuer can authorize delegation to scopes within one tenant. */
final class TenantModuleLicenses
{
    public const PURPOSE = 'tenant-module-purchase-v1';

    public function __construct(private TenantContext $context) {}

    public static function supportsPurchase(string $product): bool
    {
        return $product === BillingPurchase::PRODUCT || isset(LifetimeModuleProducts::PRODUCTS[$product]);
    }

    /** @return array<string, mixed> */
    private function proof(string $envelope, string $product, string $order, string $tenant): array
    {
        $p = app(ModuleRights::class)->verifiedPayload($envelope);
        $fields = ['product', 'module_id', 'tenant_id', 'installation_id', 'grant_id', 'order_id', 'versions', 'not_before', 'expires_at', 'revoked'];
        $billing = $product === BillingPurchase::PRODUCT;
        $definition = $billing ? ['version' => ModuleMetadata::BILLING_VERSION] : LifetimeModuleProducts::definition($product);
        if ($billing) {
            $fields[] = 'updates_until';
        }
        abort_unless(count($p) === count($fields) && ! array_diff($fields, array_keys($p))
            && $p['product'] === ($billing ? TenantBillingLicense::PURPOSE : self::PURPOSE) && $p['module_id'] === $product
            && $definition !== null
            && $p['tenant_id'] === $tenant && Str::isUuid($p['installation_id'])
            && $p['installation_id'] === config('ai.installation_id') && Str::isUuid($p['grant_id'])
            && Str::isUuid($order) && $p['order_id'] === $order && is_bool($p['revoked'])
            && is_int($p['not_before']) && ($p['expires_at'] === null || is_int($p['expires_at']))
            && $p['versions'] === [$definition['version']], 403, 'invalid_tenant_purchase');
        if ($billing) {
            abort_unless($p['expires_at'] === null && is_int($p['updates_until']) && $p['not_before'] > 0
                && $p['updates_until'] === BillingPurchase::updatesUntil($p['not_before']), 403, 'invalid_tenant_purchase');
        }

        return $p;
    }

    /** @param  array<string, mixed>  $p */
    private function active(array $p): bool
    {
        return ! $p['revoked'] && $p['not_before'] <= time() && ($p['expires_at'] === null || $p['expires_at'] > time());
    }

    public function receive(string $envelope, string $product, string $order): string
    {
        $this->context->authorizeAdmin();
        if ($product === BillingPurchase::PRODUCT) {
            TenantBillingLicense::authorizeAdministrator();
        }
        $p = $this->proof($envelope, $product, $order, $this->context->tenantId());
        $identity = ['tenant_id' => $p['tenant_id'], 'product' => $product];
        $licenses = DB::table('tenant_module_licenses')->where($identity);
        $licenses->insertOrIgnore([...$identity, 'order_id' => $order, 'grant_id' => $p['grant_id'], 'envelope' => $envelope]);
        $row = $licenses->lockForUpdate()->first();
        abort_unless($row && $row->grant_id === $p['grant_id'] && $row->order_id === $order, 409);
        $previous = $this->proof($row->envelope, $product, $order, $this->context->tenantId());
        if ($previous['revoked']) {
            return 'revoked';
        }
        if ($p['revoked']) {
            $licenses->update(['envelope' => $envelope]);

            return 'revoked';
        }
        abort_unless($p == $previous, 409);

        return 'imported';
    }

    /** Verifies the scoped purchase attached to signed installation authority without recording an assignment. */
    public function assertPaidBillingDelivery(string $envelope, string $tenant, string $order, string $grant, int $notBefore): void
    {
        $proof = $this->proof($envelope, BillingPurchase::PRODUCT, $order, $tenant);
        abort_unless($this->active($proof) && $proof['grant_id'] === $grant
            && $proof['not_before'] === $notBefore, 403, 'billing_first_delivery_purchase_invalid');
    }

    public function hasPurchase(string $product): bool
    {
        return $this->context->isActive() && DB::table('tenant_module_licenses')
            ->where(['tenant_id' => $this->context->tenantId(), 'product' => $product])->exists();
    }

    /**
     * Identity checks remain valid for authorized historical read/export after revocation.
     *
     * @return array<string, mixed>
     */
    public function billingIdentity(): array
    {
        TenantBillingLicense::authorizeAdministrator();
        $row = DB::table('tenant_module_licenses')->where([
            'tenant_id' => $this->context->tenantId(), 'product' => BillingPurchase::PRODUCT,
        ])->firstOrFail();

        return $this->proof($row->envelope, BillingPurchase::PRODUCT, $row->order_id, $this->context->tenantId());
    }

    /** @return list<array<string, mixed>> */
    public function listing(string $workspace): array
    {
        $this->context->authorizeAdmin();
        $this->context->authorizeWorkspace($workspace);
        $tenant = $this->context->tenantId();
        $recipient = DB::table('tenants')->where('id', $tenant)->value('name');
        $assignments = DB::table('tenant_module_assignments')->where(['tenant_id' => $tenant, 'workspace_id' => $workspace])->get();
        $compiled = config('official_modules.compiled', []);

        return array_values(DB::table('tenant_module_licenses')->where('tenant_id', $tenant)->orderBy('product')->get()
            ->map(function ($row) use ($assignments, $compiled, $recipient, $tenant) {
                $proof = $this->proof($row->envelope, $row->product, $row->order_id, $tenant);

                return ['product' => $row->product, 'name' => $compiled[$row->product]['name'] ?? $row->product,
                    'active' => $this->active($proof), 'revoked' => $proof['revoked'],
                    'recipient' => $recipient,
                    // The delivery envelope records validity, not the central issue event.
                    'valid_from' => $proof['not_before'] > 0 ? gmdate(DATE_ATOM, $proof['not_before']) : null,
                    'valid_until' => $proof['expires_at'] !== null ? gmdate(DATE_ATOM, $proof['expires_at']) : null,
                    'updates_until' => isset($proof['updates_until']) ? gmdate(DATE_ATOM, $proof['updates_until']) : null,
                    'assigned' => $assignments->where('grant_id', $row->grant_id)->pluck('project_id')->values()->all(),
                    'assignment_scope' => $row->product === BillingPurchase::PRODUCT ? 'workspace' : 'project'];
            })->all());
    }

    public function assign(string $product, string $workspace, ?string $project, bool $enabled): void
    {
        $this->context->authorizeAdmin();
        $this->context->authorizeWorkspace($workspace);
        if ($product === BillingPurchase::PRODUCT) {
            TenantBillingLicense::authorizeAdministrator($workspace);
            abort_unless($project === null, 422, 'tenant_billing_workspace_assignment_required');
        }
        if ($project !== null) {
            app(Participation::class)->authorize($workspace, $project);
        }
        $tenant = $this->context->tenantId();
        $row = DB::table('tenant_module_licenses')->where(['tenant_id' => $tenant, 'product' => $product])->lockForUpdate()->firstOrFail();
        $scope = ['tenant_id' => $tenant, 'grant_id' => $row->grant_id, 'workspace_id' => $workspace, 'project_id' => $project];
        if ($enabled) {
            abort_unless($this->active($this->proof($row->envelope, $product, $row->order_id, $tenant)), 403);
            $changed = DB::table('tenant_module_assignments')->insertOrIgnore($scope);
        } else {
            $changed = DB::table('tenant_module_assignments')->where($scope)->delete();
        }
        if ($changed) {
            ManagementEvents::record($enabled ? 'module.assignment.granted' : 'module.assignment.withdrawn', $this->context->userId(),
                ['product' => $product, 'grant_id' => $row->grant_id, 'project_id' => $project], $tenant, $workspace);
        }
    }

    /** @return array<string, mixed>|null */
    public function assigned(string $product, string $version, ?string $workspace, ?string $project): ?array
    {
        if (! $workspace || ! $this->context->isActive() || (! self::supportsPurchase($product) && LifetimeModuleProducts::definition($product) === null)) {
            return null;
        }
        $tenant = $this->context->tenantId();
        $row = DB::table('tenant_module_licenses')->where(['tenant_id' => $tenant, 'product' => $product])->first();
        if (! $row) {
            return null;
        }
        $p = $this->proof($row->envelope, $product, $row->order_id, $tenant);
        if (! $this->active($p) || ! in_array($version, $p['versions'], true)) {
            return null;
        }
        $assigned = DB::table('tenant_module_assignments')->where(['tenant_id' => $tenant, 'grant_id' => $p['grant_id'], 'workspace_id' => $workspace])
            ->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $project))->exists();
        if (! $assigned) {
            return null;
        }
        $this->context->authorizeWorkspace($workspace);
        if ($project !== null) {
            app(Participation::class)->authorize($workspace, $project);
        }

        return $p;
    }
}
