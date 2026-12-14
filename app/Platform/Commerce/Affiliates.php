<?php

namespace App\Platform\Commerce;

use App\Platform\AI\Scope;
use App\Platform\Identity\ManagementEvents;
use App\Platform\Identity\UserDirectory;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class Affiliates
{
    public function __construct(private AffiliateScope $scope, private AffiliateRules $rules) {}

    /** The module is opt-in independently for installation sales and each workspace. */
    public function isEnabled(?string $w): bool
    {
        return $this->scope->table('affiliate_scope_settings', $w)->value('enabled') === true;
    }

    /** @return array{enabled:bool,version:int} */
    public function settings(?string $w): array
    {
        return $this->scope->managed($w, function () use ($w) {
            $row = $this->scope->table('affiliate_scope_settings', $w)->first();

            return ['enabled' => $row ? (bool) $row->enabled : false, 'version' => $row ? (int) $row->version : 0];
        });
    }

    public function configure(?string $w, bool $enabled, int $version): void
    {
        $this->scope->managed($w, function () use ($w, $enabled, $version) {
            $tenant = $w ? app(TenantContext::class)->tenantId() : null;
            DB::table('affiliate_scope_settings')->insertOrIgnore(['scope_key' => $this->scope->key($w), 'tenant_id' => $tenant, 'workspace_id' => $w, 'enabled' => false, 'version' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $query = $this->scope->table('affiliate_scope_settings', $w);
            $row = (clone $query)->lockForUpdate()->firstOrFail();
            abort_unless($row->version === $version, 409, 'affiliate_stale_version');
            $query->update(['enabled' => $enabled, 'version' => $version + 1, 'changed_by' => auth()->id(), 'updated_at' => now()]);
            foreach ($this->scope->table('affiliate_programs', $w)->orderBy('id')->cursor() as $program) {
                $this->refreshRoutes($w, $program->id);
            }
            ManagementEvents::record($enabled ? 'affiliate.scope.enabled' : 'affiliate.scope.disabled', null, ['enabled' => $enabled, 'version' => $version + 1], $tenant, $w);
        }, true);
    }

    public function program(?string $w, string $id, bool $lock = false): \stdClass
    {
        $q = $this->scope->table('affiliate_programs', $w)->where('id', $id);

        $program = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_unless($program !== null, 404);

        return $program;
    }

    /** @param array<string,mixed> $metadata */
    public function event(?string $w, string $program, string $type, array $metadata, ?string $affiliate = null, ?string $key = null): void
    {
        $this->scope->insert('affiliate_events', $w, ['program_id' => $program, 'affiliate_id' => $affiliate, 'actor_id' => auth()->id(), 'type' => $type, 'metadata' => Scope::json($metadata), 'mutation_key' => $key]);
    }

    /** @param array<string,mixed> $input */
    public function create(?string $w, array $input): string
    {
        return $this->scope->managed($w, function () use ($w, $input) {
            $d = Validator::make($input, ['name' => ['required', 'string', 'max:120'], 'payment_account' => ['nullable', 'string', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9._:-]{0,119}\z/']])->validate();
            $id = $this->scope->insert('affiliate_programs', $w, ['name' => $d['name'], 'payment_account' => $d['payment_account'] ?? null]);
            $this->event($w, $id, 'program.created', ['status' => 'draft', 'commercial_scope' => $w ? 'operator' : 'aiblue']);

            return $id;
        }, true);
    }

    /** @param array<string,mixed> $input */
    public function update(?string $w, string $id, array $input): void
    {
        $this->scope->managed($w, function () use ($w, $id, $input) {
            $d = Validator::make($input, ['name' => ['required', 'string', 'max:120'], 'payment_account' => ['nullable', 'string', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9._:-]{0,119}\z/'], 'status' => ['required', 'in:draft,active,inactive'], 'version' => ['required', 'integer', 'min:1']])->validate();
            $p = $this->program($w, $id, true);
            abort_unless($p->version === (int) $d['version'], 409, 'affiliate_stale_version');
            abort_if(($d['payment_account'] ?? null) !== $p->payment_account && $this->scope->table('affiliate_conversions', $w)->where('program_id', $id)->exists(), 422, 'affiliate_account_frozen_after_purchase');
            if ($d['status'] === 'active') {
                abort_unless($this->isEnabled($w), 422, 'affiliate_scope_disabled');
                $rule = $this->scope->table('affiliate_rules', $w)->where('program_id', $id)->where('id', $p->current_rule_id)->first();
                abort_unless($rule && $d['payment_account'] && strtotime($rule->effective_from) <= time() && (! $rule->effective_until || strtotime($rule->effective_until) > time()), 422, 'affiliate_complete_rule_before_activation');
            }
            $this->scope->table('affiliate_programs', $w)->where('id', $id)->update(['name' => $d['name'], 'payment_account' => $d['payment_account'] ?? null, 'status' => $d['status'], 'version' => $p->version + 1, 'updated_at' => now()]);
            $this->refreshRoutes($w, $id);
            $this->event($w, $id, 'program.updated', ['status' => $d['status'], 'version' => $p->version + 1]);
        }, true);
    }

    /** @param array<string,mixed> $configuration */
    public function rule(?string $w, string $program, int $version, array $configuration): string
    {
        return $this->scope->managed($w, function () use ($w, $program, $version, $configuration) {
            $p = $this->program($w, $program, true);
            abort_unless($p->version === $version, 409, 'affiliate_stale_version');
            $d = $this->rules->validate($configuration);
            $id = $this->scope->insert('affiliate_rules', $w, ['program_id' => $program, 'configuration' => Scope::json($d), 'digest' => hash('sha256', Scope::json($d)), 'effective_from' => $d['effective_from'], 'effective_until' => $d['effective_until']]);
            $this->scope->table('affiliate_programs', $w)->where('id', $program)->update(['current_rule_id' => $id, 'version' => $p->version + 1, 'updated_at' => now()]);
            $this->refreshRoutes($w, $program);
            $this->event($w, $program, 'rule.version_created', ['rule_id' => $id, 'digest' => hash('sha256', Scope::json($d))]);

            return $id;
        }, true);
    }

    /** @param array<string,mixed> $input */
    public function affiliate(?string $w, string $program, array $input, ?string $id = null): string
    {
        return $this->scope->managed($w, function () use ($w, $program, $input, $id) {
            $this->program($w, $program, true);
            $d = Validator::make($input, ['name' => ['required', 'string', 'max:120'], 'user_id' => ['nullable', 'integer', 'min:1'], 'status' => ['required', 'in:active,inactive'], 'version' => ['nullable', 'integer', 'min:1']])->validate();
            if ($d['user_id'] ?? null) {
                // Scoped directory visibility, not a global cross-tenant identity search.
                app(UserDirectory::class)->detail((int) $d['user_id'], $w);
            }
            $values = ['name' => $d['name'], 'user_id' => empty($d['user_id']) ? null : (int) $d['user_id'], 'status' => $d['status']];
            if ($id) {
                $a = $this->scope->table('affiliates', $w)->where('program_id', $program)->where('id', $id)->lockForUpdate()->firstOrFail();
                abort_unless($a->version === (int) ($d['version'] ?? 0), 409, 'affiliate_stale_version');
                abort_if($a->user_id !== null && $a->user_id !== $values['user_id'], 422, 'affiliate_user_association_retained');
                $this->scope->table('affiliates', $w)->where('id', $id)->update([...$values, 'version' => $a->version + 1, 'updated_at' => now()]);
            } else {
                $id = $this->scope->insert('affiliates', $w, ['program_id' => $program, ...$values]);
            }
            $this->refreshRoutes($w, $program);
            $this->event($w, $program, 'affiliate.saved', ['status' => $values['status']], $id);

            return $id;
        }, true);
    }

    public function link(?string $w, string $program, string $affiliate): string
    {
        return $this->scope->managed($w, function () use ($w, $program, $affiliate) {
            $this->program($w, $program, true);
            $this->scope->table('affiliates', $w)->where('program_id', $program)->where('id', $affiliate)->firstOrFail();
            $token = Str::random(64);
            $id = $this->scope->insert('affiliate_links', $w, ['program_id' => $program, 'affiliate_id' => $affiliate, 'token_hash' => hash('sha256', $token), 'token_ciphertext' => Crypt::encryptString($token)]);
            $this->refreshRoutes($w, $program);
            $this->event($w, $program, 'link.created', ['link_id' => $id], $affiliate);

            return $id;
        }, true);
    }

    public function linkStatus(?string $w, string $program, string $id, int $version, bool $active): void
    {
        $this->scope->managed($w, function () use ($w, $program, $id, $version, $active) {
            $this->program($w, $program, true);
            $q = $this->scope->table('affiliate_links', $w)->where('program_id', $program)->where('id', $id);
            $link = $q->lockForUpdate()->firstOrFail();
            abort_unless($link->version === $version, 409, 'affiliate_stale_version');
            $q->update(['status' => $active ? 'active' : 'inactive', 'version' => $version + 1, 'updated_at' => now()]);
            $this->refreshRoutes($w, $program);
            $this->event($w, $program, 'link.status_changed', ['link_id' => $id, 'active' => $active], $link->affiliate_id);
        }, true);
    }

    private function refreshRoutes(?string $w, string $program): void
    {
        $p = $this->program($w, $program);
        $rule = $this->scope->table('affiliate_rules', $w)->where('program_id', $program)->where('id', $p->current_rule_id)->first();
        $enabled = $this->isEnabled($w);
        foreach ($this->scope->table('affiliate_links', $w)->where('program_id', $program)->orderBy('id')->cursor() as $link) {
            $affiliate = $this->scope->table('affiliates', $w)->where('program_id', $program)->where('id', $link->affiliate_id)->firstOrFail();
            DB::table('affiliate_referral_routes')->updateOrInsert(['token_hash' => $link->token_hash], ['scope_key' => $p->scope_key, 'tenant_id' => $p->tenant_id, 'workspace_id' => $w, 'program_id' => $program, 'affiliate_id' => $link->affiliate_id, 'link_id' => $link->id, 'active' => $enabled && $p->status === 'active' && $affiliate->status === 'active' && $link->status === 'active' && $rule !== null, 'rule_id' => $rule?->id, 'rule_snapshot' => $rule?->configuration, 'effective_from' => $rule?->effective_from, 'effective_until' => $rule?->effective_until]);
        }
    }

    /** @param array<string,mixed> $input */
    public function transition(?string $w, string $program, string $id, array $input): void
    {
        $this->scope->managed($w, function () use ($w, $program, $id, $input) {
            $d = Validator::make($input, ['status' => ['required', 'in:approved,cancelled,paid'], 'version' => ['required', 'integer', 'min:1'], 'reference' => ['required', 'string', 'min:8', 'max:240'], 'idempotency_key' => ['required', 'uuid']])->validate();
            $this->program($w, $program, true);
            $hash = hash('sha256', Scope::json([$program, $id, $d['status'], $d['reference']]));
            $old = $this->scope->table('affiliate_events', $w)->where('mutation_key', $d['idempotency_key'])->first();
            if ($old) {
                abort_unless((Scope::decode($old->metadata)['request_hash'] ?? '') === $hash, 409, 'affiliate_event_conflict');

                return;
            }
            $q = $this->scope->table('affiliate_commissions', $w)->where('program_id', $program)->where('id', $id);
            $c = $q->lockForUpdate()->firstOrFail();
            abort_unless($c->version === (int) $d['version'], 409, 'affiliate_stale_version');
            $allowed = ['pending' => ['approved', 'cancelled'], 'approved' => ['paid', 'cancelled']];
            abort_unless(in_array($d['status'], $allowed[$c->status] ?? [], true), 422, 'affiliate_transition_not_allowed');
            $q->update(['status' => $d['status'], 'version' => $c->version + 1, 'updated_at' => now()]);
            $this->event($w, $program, 'commission.'.$d['status'], ['commission_id' => $id, 'reference' => $d['reference'], 'request_hash' => $hash, 'classification' => $c->classification, 'funds_transferred' => false], $c->affiliate_id, $d['idempotency_key']);
        }, true);
    }

    /** @return array<string,array<string,string>> */
    private function totals(Builder $commissions): array
    {
        $totals = [];
        foreach ($commissions->selectRaw('classification,currency,status,SUM(amount_minor::numeric)::text AS amount_minor')->groupBy('classification', 'currency', 'status')->get() as $c) {
            $group = $c->classification.':'.$c->currency;
            $totals[$group][$c->status] = bcadd($totals[$group][$c->status] ?? '0', $c->amount_minor, 0);
        }

        return $totals;
    }

    /** Exact money formatting reuses the currency foundation; no floating point or FX.
     * @param array<string,array<string,string>> $totals
     * @return list<array<string,mixed>> */
    private function displayTotals(array $totals): array
    {
        $result = [];
        foreach ($totals as $key => $statuses) {
            [$classification, $currency] = explode(':', $key);
            $result[] = ['classification' => $classification, 'currency' => $currency, 'statuses' => array_map(fn ($minor) => $this->displayAmount($minor, $currency), $statuses)];
        }

        return $result;
    }

    private function displayAmount(string $minor, string $currency): string
    {
        return Money::fromMinor($minor, $currency)->format(app()->getLocale() === 'pt_BR' ? 'pt_BR' : 'en');
    }

    /** @param array<string,mixed> $filters
     * @param array<string,array{page:int,pages:int,total:int}> $pagination
     * @return Collection<int,\stdClass> */
    private function page(Builder $query, string $name, array $filters, array &$pagination): Collection
    {
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / 25));
        $page = max(1, min($pages, (int) ($filters[$name.'_page'] ?? 1)));
        $pagination[$name] = ['page' => $page, 'pages' => $pages, 'total' => $total];

        return $query->offset(($page - 1) * 25)->limit(25)->get();
    }

    private function available(\stdClass $link): bool
    {
        $route = DB::table('affiliate_referral_routes')->where('link_id', $link->id)->first();

        return $route && $route->active && strtotime($route->effective_from) <= now()->timestamp && (! $route->effective_until || strtotime($route->effective_until) > now()->timestamp);
    }

    /** @param array<string,mixed> $filters
     * @return array<string,mixed> */
    public function listing(?string $w, array $filters): array
    {
        return $this->scope->managed($w, function () use ($w, $filters) {
            $page = max(1, min(100000, (int) ($filters['page'] ?? 1)));
            $q = $this->scope->table('affiliate_programs', $w);
            if (! empty($filters['q'])) {
                $q->whereLike('name', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['q']).'%');
            }
            $pagination = [];
            $programs = $this->page($q->orderByDesc('created_at')->orderBy('id'), 'programs', $filters, $pagination);
            $p = ! empty($filters['program']) ? $this->program($w, $filters['program']) : $programs->first();
            if (! $p) {
                return ['programs' => [], 'selected' => null, 'pagination' => $pagination, 'scope_settings' => $this->settings($w), 'commercial_scope' => $w ? 'operator' : 'aiblue'];
            }
            $list = fn (string $table) => $this->scope->table($table, $w)->where('program_id', $p->id);
            $commissions = $list('affiliate_commissions');
            if (! empty($filters['status'])) {
                $commissions->where('status', $filters['status']);
            }
            $links = $this->page($list('affiliate_links')->orderByDesc('created_at')->orderBy('id'), 'links', $filters, $pagination)->map(fn ($l) => ['id' => $l->id, 'affiliate_id' => $l->affiliate_id, 'affiliate_name' => $list('affiliates')->where('id', $l->affiliate_id)->value('name'), 'status' => $l->status, 'available' => $this->available($l), 'version' => $l->version, 'url' => url('/r/'.Crypt::decryptString($l->token_ciphertext))]);
            $affiliates = $this->page($list('affiliates')->select(['id', 'name', 'user_id', 'status', 'version'])->orderBy('name')->orderBy('id'), 'affiliates', $filters, $pagination);
            $rules = $this->page($list('affiliate_rules')->orderByDesc('created_at')->orderBy('id'), 'rules', $filters, $pagination)->map(fn ($r) => [...(array) $r, 'configuration' => Scope::decode($r->configuration)]);
            $events = $this->page($list('affiliate_events')->orderByDesc('created_at')->orderBy('id'), 'events', $filters, $pagination);
            $conversions = $this->page($list('affiliate_conversions')->orderByDesc('created_at')->orderBy('id'), 'conversions', $filters, $pagination)->map(fn ($c) => [...(array) $c, 'amount_formatted' => $this->displayAmount($c->amount_minor, $c->currency)]);
            $totals = $this->totals($list('affiliate_commissions'));
            $rows = (clone $commissions)->orderByDesc('created_at')->orderBy('id')->offset(($page - 1) * 25)->limit(25)->get()->map(fn ($c) => [...(array) $c, 'amount_formatted' => $this->displayAmount($c->amount_minor, $c->currency)]);

            return ['commercial_scope' => $w ? 'operator' : 'aiblue', 'programs' => $programs, 'selected' => $p, 'scope_settings' => $this->settings($w), 'pagination' => $pagination, 'rules' => $rules, 'affiliates' => $affiliates, 'links' => $links, 'clicks' => $list('affiliate_visits')->count(), 'signups' => $list('affiliate_signups')->count(), 'conversions' => $conversions, 'commissions' => $rows, 'commission_count' => (clone $commissions)->count(), 'page' => $page, 'totals_minor' => $totals, 'totals' => $this->displayTotals($totals), 'events' => $events];
        });
    }

    /** @return list<array<string,mixed>> */
    public function ownResults(): array
    {
        return $this->scope->own(function () {
            return DB::table('affiliates')->where('user_id', auth()->id())->orderBy('name')->limit(100)->get()->map(function ($a) {
                $program = DB::table('affiliate_programs')->where('id', $a->program_id)->firstOrFail();
                $commissions = DB::table('affiliate_commissions')->where('affiliate_id', $a->id);

                $totals = $this->totals(clone $commissions);

                return ['id' => $a->id, 'name' => $a->name, 'status' => $a->status, 'program' => $program->name, 'commercial_scope' => $a->tenant_id ? 'operator' : 'aiblue', 'clicks' => DB::table('affiliate_visits')->where('affiliate_id', $a->id)->count(), 'signups' => DB::table('affiliate_signups')->where('affiliate_id', $a->id)->count(), 'totals_minor' => $totals, 'totals' => $this->displayTotals($totals), 'links' => DB::table('affiliate_links')->where('affiliate_id', $a->id)->orderByDesc('created_at')->limit(50)->get()->map(fn ($link) => ['id' => $link->id, 'status' => $link->status, 'available' => $this->available($link), 'url' => url('/r/'.Crypt::decryptString($link->token_ciphertext))]), 'commissions' => $commissions->orderByDesc('created_at')->limit(50)->get(['created_at', 'currency', 'amount_minor', 'classification', 'status'])->map(fn ($c) => (object) [...(array) $c, 'amount_formatted' => $this->displayAmount($c->amount_minor, $c->currency)])];
            })->all();
        });
    }
}
