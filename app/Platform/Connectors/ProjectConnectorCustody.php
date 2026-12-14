<?php

namespace App\Platform\Connectors;

use App\Contracts\ConnectorCredentials;
use App\Contracts\ConnectorLease;
use App\Contracts\CustomerCalendarConnection;
use App\Contracts\ProjectConnectorHost;
use App\Platform\AI\ProjectAccess;
use App\Platform\AI\Scope;
use App\Platform\Modules\OfficialModules;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Host-owned custody; the independent connection commits claims before network I/O.
 * It uses the same runtime role/database and re-verifies tenant/project RLS, not a
 * migrator/bypass role. No lease expiry, blind replay or positive grant cache. */
final class ProjectConnectorCustody implements CustomerCalendarConnection, ProjectConnectorHost
{
    private const MODULES = [
        'google_calendar' => 'official.connector.google_calendar',
        'notion' => 'official.connector.notion',
        'slack' => 'official.connector.slack',
        'google_meet' => 'official.meeting-intelligence',
    ];

    private function guard(string $w, string $p, string $provider, bool $manage = true, bool $license = true): void
    {
        abort_unless(isset(self::MODULES[$provider]), 404);
        app(Scope::class)->get('ai_projects', $w, $p);
        if ($manage) {
            app(ProjectAccess::class)->authorizeManage($w, $p);
        }
        if ($license) {
            app(OfficialModules::class)->assertActive(self::MODULES[$provider], $w, $p);
        }
    }

    /** The outer TenantContext transaction may roll back: state/claims must not. */
    private function durable(Closure $work): mixed
    {
        $ctx = app(TenantContext::class);
        $tenant = $ctx->tenantId();
        $user = $ctx->userId();
        $configuration = config('database.connections.pgsql');
        abort_unless(is_array($configuration) && ($configuration['driver'] ?? null) === 'pgsql', 503, 'connector_custody_unavailable');
        $name = 'connector_custody';
        config(['database.connections.'.$name => $configuration]);
        $db = DB::connection($name);
        abort_unless($db->transactionLevel() === 0, 409, 'connector_custody_busy');
        try {
            return $db->transaction(function () use ($db, $tenant, $user, $work) {
                $db->select("select set_config('platform.tenant_id',?,true),set_config('platform.user_id',?,true)", [$tenant, (string) $user]);
                $db->statement("SET LOCAL lock_timeout='3s'");
                $db->statement("SET LOCAL statement_timeout='12s'");

                return $work($db);
            });
        } catch (ConnectorFailure|HttpException $safe) {
            throw $safe;
        } catch (\Throwable) {
            // Never expose query parameters, encrypted custody or driver diagnostics.
            throw new ConnectorFailure('connector_custody_unavailable');
        } finally {
            DB::purge($name);
        }
    }

    private function rows(Connection $db, string $table, string $w, string $p): Builder
    {
        return $db->table($table)->where('tenant_id', app(TenantContext::class)->tenantId())->where('workspace_id', $w)->where('project_id', $p);
    }

    /** A scoped UPDATE can affect zero rows after grant loss. Never dispatch on it.
     * @param array<string,mixed> $values */
    private function updateOne(Builder $query, #[\SensitiveParameter] array $values): void
    {
        if ($query->update($values) !== 1) {
            throw new ConnectorFailure('connector_authorization_required');
        }
    }

    private function row(Connection $db, string $w, string $p, string $provider, bool $lock = false): stdClass
    {
        $q = $this->rows($db, 'connector_accounts', $w, $p)->where('provider', $provider);
        if ($lock) {
            $q->lockForUpdate();
        }

        $row = $q->first();
        if (! $row) {
            throw new ConnectorFailure('connector_authorization_required');
        }

        return $row;
    }

    private function personalAccount(stdClass $account): bool
    {
        return $account->provider !== 'google_meet' || (int) $account->created_by === app(TenantContext::class)->userId();
    }

    private function delegate(Connection $db, stdClass $a): void
    {
        abort_unless($this->personalAccount($a), 403, 'connector_authorization_required');
        $ok = $db->selectOne('select public.platform_connector_delegate(?::uuid,?::uuid,?::uuid,?::bigint) as allowed', [$a->tenant_id, $a->workspace_id, $a->project_id, $a->created_by]);
        if (! $ok?->allowed) {
            throw new ConnectorFailure('connector_authorization_required');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(stdClass $a): array
    {
        try {
            return Scope::decode(Crypt::decryptString($a->credentials ?? ''));
        } catch (\Throwable) {
            throw new ConnectorFailure('connector_authorization_required');
        }
    }

    /**
     * @param  array<string, mixed>  $c
     */
    private function value(array $c): ConnectorCredentials
    {
        try {
            return new ConnectorCredentials($c['access_token'], $c['refresh_token'] ?? null, (int) $c['expires_at'], $c['scope']);
        } catch (\Throwable) {
            throw new ConnectorFailure('connector_authorization_required');
        }
    }

    private function encrypted(#[\SensitiveParameter] ConnectorCredentials $c): string
    {
        abort_unless($c->expiresAt > time(), 422, 'connector_expired');

        return Crypt::encryptString(Scope::json(['access_token' => $c->accessToken, 'refresh_token' => $c->refreshToken, 'expires_at' => $c->expiresAt, 'scope' => $c->scope]));
    }

    public function begin(string $workspace, string $project, string $provider, string $session, string $intent = 'read'): array
    {
        $this->guard($workspace, $project, $provider);
        abort_unless(in_array($intent, ['read', 'write'], true), 422);
        $state = Str::random(64);
        $verifier = Str::random(96);
        $this->durable(function ($db) use ($workspace, $project, $provider, $session, $intent, $state, $verifier) {
            $db->table('ai_projects')->where('id', $project)->lockForUpdate()->firstOrFail();
            abort_if($this->rows($db, 'connector_oauth_states', $workspace, $project)->where('expires_at', '>', now())->whereNull('consumed_at')->count() >= 5, 429);
            $existing = $this->rows($db, 'connector_accounts', $workspace, $project)->where('provider', $provider)->lockForUpdate()->first();
            $generation = (string) Str::uuid();
            $values = ['created_by' => app(TenantContext::class)->userId(), 'credentials' => null, 'generation' => $generation, 'credential_revision' => (string) Str::uuid(), 'selection' => '[]', 'status' => 'authorization_pending', 'renewal_claim' => null, 'renewal_state' => null, 'updated_at' => now()];
            if ($existing) {
                abort_unless($this->personalAccount($existing), 403, 'connector_authorization_required');
                $this->rows($db, 'connector_items', $workspace, $project)->where('account_id', $existing->id)->update(['enabled' => false]);
                $this->updateOne($this->rows($db, 'connector_accounts', $workspace, $project)->where('id', $existing->id), $values);
            } else {
                $db->table('connector_accounts')->insert(['id' => (string) Str::uuid(), 'tenant_id' => app(TenantContext::class)->tenantId(), 'workspace_id' => $workspace, 'project_id' => $project, 'provider' => $provider, 'created_at' => now(), ...$values]);
            }
            $db->table('connector_oauth_states')->insert(['id' => (string) Str::uuid(), 'tenant_id' => app(TenantContext::class)->tenantId(), 'workspace_id' => $workspace, 'project_id' => $project, 'provider' => $provider, 'expected_generation' => $generation, 'created_by' => app(TenantContext::class)->userId(), 'state_hash' => hash('sha256', $state), 'session_hash' => hash('sha256', $session), 'verifier' => Crypt::encryptString(Scope::json(['verifier' => $verifier, 'intent' => $intent])), 'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now()]);
        });

        return ['state' => $state, 'verifier' => $verifier];
    }

    public function consume(string $workspace, string $project, string $provider, string $session, string $state): array
    {
        $this->guard($workspace, $project, $provider);

        return $this->durable(function ($db) use ($workspace, $project, $provider, $session, $state) {
            $row = $this->rows($db, 'connector_oauth_states', $workspace, $project)->where('provider', $provider)->where('state_hash', hash('sha256', $state))->lockForUpdate()->first();
            abort_unless($row && $row->created_by === app(TenantContext::class)->userId() && hash_equals($row->session_hash, hash('sha256', $session)) && ! $row->consumed_at && strtotime($row->expires_at) > time(), 403, 'connector_state_invalid');
            $a = $this->row($db, $workspace, $project, $provider, true);
            abort_unless($a->generation === $row->expected_generation && $a->status === 'authorization_pending', 409, 'connector_state_changed');
            $this->updateOne($this->rows($db, 'connector_oauth_states', $workspace, $project)->where('id', $row->id), ['consumed_at' => now()]);

            return [...Scope::decode(Crypt::decryptString($row->verifier)), 'claim' => $row->id];
        });
    }

    public function connect(string $workspace, string $project, string $provider, #[\SensitiveParameter] ConnectorCredentials $credentials, string $claim): void
    {
        $this->guard($workspace, $project, $provider);
        $encrypted = $this->encrypted($credentials);
        $this->durable(function ($db) use ($workspace, $project, $provider, $encrypted, $claim) {
            $db->table('ai_projects')->where('id', $project)->lockForUpdate()->firstOrFail();
            $q = $this->rows($db, 'connector_accounts', $workspace, $project)->where('provider', $provider);
            $row = $q->lockForUpdate()->firstOrFail();
            $state = $this->rows($db, 'connector_oauth_states', $workspace, $project)->where('id', $claim)->where('provider', $provider)->lockForUpdate()->first();
            abort_unless($state && $state->created_by === app(TenantContext::class)->userId() && $state->consumed_at !== null && $state->completed_at === null && strtotime($state->expires_at) > time() && $state->expected_generation === $row->generation && $row->status === 'authorization_pending', 409, 'connector_state_changed');
            $this->updateOne($this->rows($db, 'connector_oauth_states', $workspace, $project)->where('id', $claim), ['completed_at' => now()]);
            $values = ['created_by' => app(TenantContext::class)->userId(), 'credentials' => $encrypted, 'generation' => (string) Str::uuid(), 'credential_revision' => (string) Str::uuid(), 'selection' => '[]', 'status' => 'connected', 'renewal_state' => null, 'renewal_claim' => null, 'updated_at' => now()];
            $this->rows($db, 'connector_items', $workspace, $project)->where('account_id', $row->id)->update(['enabled' => false]);
            $this->updateOne($q, $values);
        });
    }

    public function customerCalendar(string $workspace, string $project, ?string $calendar = null): array
    {
        abort_unless(app(CalendarCustomerAccess::class)->allowed($workspace, $project), 403, 'connector_plan_unavailable');

        return $this->durable(function ($db) use ($workspace, $project, $calendar) {
            $row = $this->rows($db, 'connector_accounts', $workspace, $project)->where('provider', 'google_calendar')->first();
            if (! $row || $row->status !== 'connected' || $row->renewal_state !== null) {
                return ['selection' => [], 'lease' => null];
            }
            $this->delegate($db, $row);
            $credentials = $this->value($this->decode($row));
            if ($credentials->expiresAt <= time() + 60 || ! in_array('https://www.googleapis.com/auth/calendar.events.freebusy', preg_split('/\s+/', $credentials->scope) ?: [], true)) {
                return ['selection' => [], 'lease' => null];
            }
            $selection = array_map(fn ($entry) => [
                'id' => $entry['id'], 'name' => $entry['name'], 'timeZone' => $entry['timeZone'],
            ], Scope::decode($row->selection));

            return ['selection' => $selection, 'lease' => $calendar !== null && in_array($calendar, array_column($selection, 'id'), true)
                ? new ConnectorLease($credentials, $row->generation, $row->credential_revision)
                : null];
        });
    }

    public function account(string $workspace, string $project, string $provider): ?array
    {
        $this->guard($workspace, $project, $provider, license: false);

        return $this->durable(function ($db) use ($workspace, $project, $provider) {
            $a = $this->rows($db, 'connector_accounts', $workspace, $project)->where('provider', $provider)->first();
            if (! $a || ! $this->personalAccount($a)) {
                return null;
            }
            $status = $a->status;
            try {
                if ($status === 'connected') {
                    $this->delegate($db, $a);
                    $c = $this->decode($a);
                    if ($a->renewal_state !== null) {
                        $status = 'recovery_required';
                    } elseif (($c['expires_at'] ?? 0) <= time()) {
                        $status = isset($c['refresh_token']) ? 'renewal_required' : 'expired';
                    }
                }
            } catch (ConnectorFailure) {
                $status = 'authorization_required';
            }

            return ['id' => $a->id, 'status' => $status, 'generation' => $a->generation, 'revision' => $a->credential_revision, 'selection' => Scope::decode($a->selection)];
        });
    }

    private function assertSelectionEntry(mixed $entry): void
    {
        abort_unless(is_array($entry) && is_string($entry['id'] ?? null)
            && is_string($entry['name'] ?? null), 422, 'connector_selection_invalid');
        abort_unless(strlen($entry['id']) <= 300 && strlen($entry['name']) <= 300 && count($entry) <= 4
            && count(array_filter($entry, 'is_string')) === count($entry), 422, 'connector_selection_invalid');
    }

    public function select(string $workspace, string $project, string $provider, array $selection, string $generation): void
    {
        $this->guard($workspace, $project, $provider);
        abort_unless(count($selection) <= 10, 422, 'connector_selection_limit');
        foreach ($selection as $entry) {
            $this->assertSelectionEntry($entry);
        }
        $this->durable(function ($db) use ($workspace, $project, $provider, $selection, $generation) {
            $a = $this->row($db, $workspace, $project, $provider, true);
            $this->delegate($db, $a);
            abort_unless($a->generation === $generation && $a->status === 'connected' && $a->renewal_state === null, 422, 'connector_authorization_required');
            $this->rows($db, 'connector_items', $workspace, $project)->where('account_id', $a->id)->update(['enabled' => false]);
            $this->updateOne($this->rows($db, 'connector_accounts', $workspace, $project)->where('id', $a->id), ['selection' => Scope::json($selection), 'generation' => (string) Str::uuid(), 'updated_at' => now()]);
        });
    }

    public function credentials(string $workspace, string $project, string $provider, Closure $renew, ?string $generation = null): ConnectorLease
    {
        $this->guard($workspace, $project, $provider);
        $claim = $this->durable(function ($db) use ($workspace, $project, $provider, $generation) {
            $a = $this->row($db, $workspace, $project, $provider, true);
            $this->delegate($db, $a);
            if ($generation !== null && $a->generation !== $generation) {
                throw new ConnectorFailure('connector_state_changed');
            }
            if ($a->status !== 'connected') {
                throw new ConnectorFailure('connector_authorization_required');
            }
            if ($a->renewal_state !== null) {
                throw new ConnectorFailure('connector_recovery_required');
            }
            $c = $this->value($this->decode($a));
            if ($c->expiresAt > time() + 60) {
                return ['value' => new ConnectorLease($c, $a->generation, $a->credential_revision)];
            }
            if (! $c->refreshToken) {
                throw new ConnectorFailure('connector_expired');
            }
            $id = (string) Str::uuid();
            $this->updateOne($this->rows($db, 'connector_accounts', $workspace, $project)->where('id', $a->id), ['renewal_state' => 'dispatching', 'renewal_claim' => $id, 'updated_at' => now()]);

            return ['old' => $c, 'id' => $a->id, 'claim' => $id, 'generation' => $a->generation];
        });
        if (isset($claim['value'])) {
            return $claim['value'];
        }
        try {
            $fresh = $renew($claim['old']);
            $encrypted = $this->encrypted($fresh);
            $revision = (string) Str::uuid();
            $this->guard($workspace, $project, $provider);
            $this->durable(function ($db) use ($workspace, $project, $provider, $claim, $encrypted, $revision) {
                $a = $this->row($db, $workspace, $project, $provider, true);
                $this->delegate($db, $a);
                abort_unless($a->id === $claim['id'] && $a->generation === $claim['generation'] && $a->renewal_claim === $claim['claim'] && $a->renewal_state === 'dispatching' && $a->status === 'connected', 409, 'connector_state_changed');
                $this->updateOne($this->rows($db, 'connector_accounts', $workspace, $project)->where('id', $a->id), ['credentials' => $encrypted, 'credential_revision' => $revision, 'renewal_state' => null, 'renewal_claim' => null, 'updated_at' => now()]);
            });

            return new ConnectorLease($fresh, $claim['generation'], $revision);
        } catch (\Throwable) {
            try {
                $this->durable(fn ($db) => $this->rows($db, 'connector_accounts', $workspace, $project)->where('id', $claim['id'])->where('generation', $claim['generation'])->where('renewal_claim', $claim['claim'])->update(['renewal_state' => 'recovery_required', 'updated_at' => now()]));
            } catch (\Throwable) {
            }
            throw new ConnectorFailure('connector_recovery_required');
        }
    }

    public function invalidate(string $workspace, string $project, string $provider, string $generation, string $revision): void
    {
        $this->guard($workspace, $project, $provider, license: false);
        $this->durable(function ($db) use ($workspace, $project, $provider, $generation, $revision) {
            $query = $this->rows($db, 'connector_accounts', $workspace, $project)->where('provider', $provider)->where('generation', $generation)->where('credential_revision', $revision);
            if ($provider === 'google_meet') {
                $query->where('created_by', app(TenantContext::class)->userId());
            }
            $query->update(['status' => 'authorization_required', 'updated_at' => now()]);
        });
    }

    public function disconnect(string $workspace, string $project, string $provider): void
    {
        $this->guard($workspace, $project, $provider, license: false);
        $this->durable(function ($db) use ($workspace, $project, $provider) {
            $a = $this->row($db, $workspace, $project, $provider, true);
            abort_unless($this->personalAccount($a), 403, 'connector_authorization_required');
            $this->rows($db, 'connector_items', $workspace, $project)->where('account_id', $a->id)->update(['enabled' => false]);
            $this->updateOne($this->rows($db, 'connector_accounts', $workspace, $project)->where('id', $a->id), ['status' => 'disconnected', 'credentials' => null, 'selection' => '[]', 'generation' => (string) Str::uuid(), 'renewal_claim' => null, 'renewal_state' => null, 'updated_at' => now()]);
        });
    }
}
