<?php

namespace App\Platform\Modules;

use App\Contracts\HostedProductAccess;
use App\Contracts\HostedProPeriods;
use App\Contracts\VerifiedHostedProPeriod;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

final class HostedProSelections
{
    private const PLAN = 'hosted.pro';

    private const SLOTS = [1 => ['slot_one', 'next_one'], 2 => ['slot_two', 'next_two']];

    public function __construct(private TenantContext $context) {}

    /** Public UI projection inside the verified tenant context.
     * @return array<string,mixed>|null */
    public function listing(): ?array
    {
        $tenant = $this->context->tenantId();
        if (! app()->bound(HostedProductAccess::class) || app(HostedProductAccess::class)->planForTenant($tenant) !== self::PLAN) {
            return null;
        }

        $period = $this->period($tenant);
        $latest = $this->latest($tenant);
        $values = $period ? $this->project($period, $latest) : null;
        $eligible = $this->eligible();
        $slots = [];
        foreach (self::SLOTS as $number => [$selected, $next]) {
            $choice = $values ? $values[$selected] : ($latest->{$selected} ?? null);
            $slots[] = [
                'slot' => $number,
                'selected' => $choice,
                'active' => $values && $choice !== null && isset($eligible[$choice]) ? $choice : null,
                'scheduled' => $values ? $values[$next] : ($latest->{$next} ?? null),
            ];
        }

        return [
            'endpoint' => '/tenants/'.$tenant.'/extensions/hosted-pro',
            'can_manage' => $this->context->canManage(),
            'period' => $values ? $period->key() : null,
            'period_end' => $values ? $period->endsAt : null,
            'eligible' => array_keys($eligible),
            'slots' => $slots,
        ];
    }

    /** Live check called after the module's activation, version and project checks. */
    public function allows(string $module, string $version): bool
    {
        if (! app()->bound(HostedProPeriods::class) || ($this->eligible()[$module] ?? null) !== $version) {
            return false;
        }

        $tenant = $this->context->tenantId();
        $period = $this->period($tenant);
        $values = $period ? $this->project($period, $this->latest($tenant)) : null;

        return $values !== null && in_array($module, [$values['slot_one'], $values['slot_two']], true);
    }

    public function change(string $expectedPeriod, int $slot, string $action, ?string $product): void
    {
        $this->context->authorizeAdmin();
        $tenant = $this->context->tenantId();
        abort_unless(isset(self::SLOTS[$slot]) && in_array($action, ['claim', 'schedule', 'keep'], true), 422);

        DB::transaction(function () use ($tenant, $expectedPeriod, $slot, $action, $product) {
            DB::table('tenants')->where('id', $tenant)->lock('FOR NO KEY UPDATE')->firstOrFail();
            $this->context->authorizeAdmin();
            $period = $this->period($tenant);
            abort_unless($period && hash_equals($period->key(), $expectedPeriod), 409, 'hosted_pro_paid_period_changed');

            $latest = $this->latest($tenant);
            $values = $this->project($period, $latest);
            abort_unless($values !== null, 409, 'hosted_pro_paid_period_changed');
            [$selected, $next] = self::SLOTS[$slot];
            if ($action === 'keep') {
                $values[$next] = null;
            } else {
                abort_unless($product !== null && isset($this->eligible()[$product]), 422, 'hosted_pro_extension_ineligible');
                abort_unless($action === 'claim' ? $values[$selected] === null : $values[$selected] !== null, 409, 'hosted_pro_slot_changed');
                [$other, $otherNext] = self::SLOTS[$slot === 1 ? 2 : 1];
                abort_if(in_array($product, [$values[$selected], $values[$other], $values[$otherNext]], true), 409, 'hosted_pro_already_selected');
                $values[$action === 'claim' ? $selected : $next] = $product;
            }

            $write = [...$values, 'updated_by' => $this->context->userId(), 'updated_at' => now()];
            if ($latest && (int) $latest->starts_at === $period->startsAt) {
                $changed = $this->rows($tenant)->where('starts_at', $period->startsAt)->update($write);
                abort_unless($changed === 1, 409, 'hosted_pro_slot_changed');
            } else {
                $this->rows($tenant)->insert([...$write, 'tenant_id' => $tenant, 'installation_id' => $period->installation, 'starts_at' => $period->startsAt, 'ends_at' => $period->endsAt, 'created_at' => now()]);
            }
        });
    }

    private function period(string $tenant): ?VerifiedHostedProPeriod
    {
        if (! app()->bound(HostedProductAccess::class) || ! app()->bound(HostedProPeriods::class)
            || app(HostedProductAccess::class)->activePlanForTenant($tenant) !== self::PLAN) {
            return null;
        }

        $period = app(HostedProPeriods::class)->currentForTenant($tenant);
        $now = now()->timestamp;
        if (! $period || $period->tenant !== $tenant || $period->installation === ''
            || $period->installation !== config('ai.installation_id') || $period->startsAt <= 0
            || $period->startsAt > $now || $now >= $period->endsAt) {
            return null;
        }

        return $period;
    }

    /** Effective choices come from a verified period even before anyone visits the center.
     * @return array{slot_one:?string,slot_two:?string,next_one:?string,next_two:?string}|null */
    private function project(VerifiedHostedProPeriod $period, ?stdClass $latest): ?array
    {
        if ($latest && (int) $latest->starts_at === $period->startsAt) {
            if ((int) $latest->ends_at !== $period->endsAt) {
                return null;
            }

            return ['slot_one' => $latest->slot_one, 'slot_two' => $latest->slot_two, 'next_one' => $latest->next_one, 'next_two' => $latest->next_two];
        }
        if ($latest && (int) $latest->ends_at > $period->startsAt) {
            return null;
        }

        return ['slot_one' => $latest->next_one ?? $latest?->slot_one, 'slot_two' => $latest->next_two ?? $latest?->slot_two, 'next_one' => null, 'next_two' => null];
    }

    private function latest(string $tenant): ?stdClass
    {
        return $this->rows($tenant)->orderByDesc('starts_at')->first();
    }

    private function rows(string $tenant): Builder
    {
        return DB::table('hosted_pro_extension_periods')->where('tenant_id', $tenant)->where('installation_id', (string) config('ai.installation_id'));
    }

    /** @return array<string,string> Module IDs and the currently active compiled versions. */
    private function eligible(): array
    {
        $ready = [];
        foreach (config('official_modules.compiled', []) as $id => $module) {
            if (($module['hosted_pro_eligible'] ?? false) !== true || ($module['release_ready'] ?? false) !== true
                || in_array($id, ['connector.google_drive', 'connector.github', 'official.connector.google_drive', 'official.connector.github'], true)
                || ($module['commercial'] ?? null) !== true || ($module['planned'] ?? false) !== false
                || ! in_array(ModuleMetadata::category($module), ['connector', 'skill', 'vertical'], true)
                || ($module['id'] ?? null) !== $id || ! is_string($module['version'] ?? null)
                || preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $module['version']) !== 1) {
                continue;
            }
            $ready[$id] = $module['version'];
        }
        if ($ready === []) {
            return [];
        }

        return DB::table('official_module_states')->where('active', true)->whereIn('id', array_keys($ready))
            ->pluck('version', 'id')->filter(fn ($version, $id) => $ready[$id] === $version)->all();
    }
}
