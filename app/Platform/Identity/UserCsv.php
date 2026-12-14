<?php

namespace App\Platform\Identity;

use App\Jobs\SendCsvInvitation;
use App\Models\User;
use App\Platform\Tenancy\TenantContext;
use App\Policies\WorkspacePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Bounded, private, scoped CSV operations. Imports issue invitations, never identities. */
final class UserCsv
{
    private function flags(int $actor, ?string $workspace): void
    {
        DB::select("select set_config('platform.csv_actor', ?, true), set_config('platform.csv_workspace', ?, true), set_config('platform.csv_installation', ?, true)", [(string) $actor, $workspace ?? '', $workspace === null ? '1' : '0']);
    }

    private function authorize(?string $workspace, bool $write = false): void
    {
        app(UserDirectory::class)->authorize($workspace, $write);
        $this->flags((int) auth()->id(), $workspace);
    }

    private function existing(string $workspace, string $email): bool
    {
        return DB::table('workspace_memberships')->join('users', 'users.id', '=', 'workspace_memberships.user_id')->where('workspace_memberships.workspace_id', $workspace)->where('workspace_memberships.access_scope', 'full')->where('users.email', $email)->exists()
            || DB::table('invitations')->where('workspace_id', $workspace)->where('email', $email)->whereNull('project_id')->whereNull('declined_at')->whereNull('revoked_at')->whereNull('accepted_at')->where('expires_at', '>', now())->exists();
    }

    private function operation(string $id, ?string $workspace): \stdClass
    {
        return DB::table('user_csv_operations')->where('actor_id', auth()->id())->where('workspace_id', $workspace)->where('id', $id)->where('expires_at', '>', now())->firstOrFail();
    }

    public function preview(string $workspace, string $bytes, string $delimiter, string $duplicates): string
    {
        return DB::transaction(function () use ($workspace, $bytes, $delimiter, $duplicates) {
            $this->authorize($workspace, true);
            $rows = app(UserCsvFormat::class)->decode($bytes, $delimiter, $duplicates);
            // Serializes identical submissions and invitations inside this workspace.
            DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', json_encode([$workspace, auth()->id(), hash('sha256', $bytes), $delimiter, $duplicates], JSON_THROW_ON_ERROR));
            $previous = DB::table('user_csv_operations')->where('request_hash', $hash)->where('expires_at', '>', now())->first();
            if ($previous) {
                return $previous->id;
            }
            abort_if(DB::table('user_csv_operations')->where('actor_id', auth()->id())->where('expires_at', '>', now())->count() >= 20, 429, 'csv_operation_limit');
            $id = (string) Str::uuid();
            $tenant = app(TenantContext::class)->tenantId();
            DB::table('user_csv_operations')->insert(['id' => $id, 'actor_id' => auth()->id(), 'tenant_id' => $tenant, 'workspace_id' => $workspace, 'kind' => 'import', 'state' => 'preview', 'request_hash' => $hash, 'actor_version' => auth()->user()->management_version, 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
            foreach ($rows as $row) {
                if ($row['status'] === 'ready' && $this->existing($workspace, $row['email'])) {
                    $row['status'] = 'already_scoped';
                }
                DB::table('user_csv_rows')->insert(['id' => (string) Str::uuid(), 'operation_id' => $id, 'number' => $row['number'], 'state' => $row['status'], 'error' => $row['error'], 'private_content' => Crypt::encryptString(json_encode(['email' => $row['email'], 'name' => $row['name']], JSON_THROW_ON_ERROR)), 'created_at' => now(), 'updated_at' => now()]);
            }
            ManagementEvents::record('users.csv_previewed', null, ['operation' => $id, 'rows' => count($rows)], $tenant, $workspace);

            return $id;
        });
    }

    /** @return array<string,mixed> */
    public function view(string $id, ?string $workspace, int $page = 1): array
    {
        return DB::transaction(function () use ($id, $workspace, $page) {
            $this->authorize($workspace);
            $op = $this->operation($id, $workspace);
            $q = DB::table('user_csv_rows')->where('operation_id', $id);
            $counts = (clone $q)->selectRaw('state, count(*) as count')->groupBy('state')->pluck('count', 'state')->all();
            $items = (clone $q)->orderBy('number')->offset((max(1, $page) - 1) * 25)->limit(25)->get()->map(function ($r) {
                $data = $r->private_content ? json_decode(Crypt::decryptString($r->private_content), true, 8, JSON_THROW_ON_ERROR) : [];

                return ['number' => $r->number, 'email' => $data['email'] ?? '', 'name' => $data['name'] ?? '', 'state' => $r->state, 'error' => $r->error];
            })->all();
            $uncertain = (clone $q)->where('state', 'sending')->where('claimed_at', '<', now()->subMinutes(2))->count();

            return ['id' => $id, 'kind' => $op->kind, 'state' => $op->state, 'expires_at' => CarbonImmutable::parse($op->expires_at)->toIso8601String(), 'counts' => $counts, 'items' => $items, 'page' => $page, 'pages' => max(1, (int) ceil(array_sum($counts) / 25)), 'unresolved_sends' => $uncertain];
        });
    }

    public function confirm(string $workspace, string $id): void
    {
        DB::transaction(function () use ($workspace, $id) {
            $this->authorize($workspace, true);
            $this->operation($id, $workspace);
            $op = DB::table('user_csv_operations')->where('id', $id)->lockForUpdate()->firstOrFail();
            if ($op->state !== 'preview') {
                return; // Confirmation/replay never requeues accepted work.
            }
            if (DB::table('user_csv_rows')->where('operation_id', $id)->where('state', 'invalid')->exists()) {
                throw ValidationException::withMessages(['file' => 'csv_correct_invalid_rows']);
            }
            DB::table('user_csv_operations')->where('id', $id)->update(['state' => 'queued', 'actor_version' => auth()->user()->management_version, 'authorized_until' => now()->addHour(), 'updated_at' => now()]);
            DB::table('user_csv_rows')->where('operation_id', $id)->where('state', 'ready')->update(['state' => 'queued', 'updated_at' => now()]);
            foreach (DB::table('user_csv_rows')->where('operation_id', $id)->where('state', 'queued')->pluck('id') as $row) {
                SendCsvInvitation::dispatch((int) auth()->id(), app(TenantContext::class)->tenantId(), $workspace, $id, $row);
            }
            $this->summarize($id);
            ManagementEvents::record('users.csv_confirmed', null, ['operation' => $id], app(TenantContext::class)->tenantId(), $workspace);
        });
    }

    private function workerAllowed(int $actor, string $tenant, string $workspace, \stdClass $op): bool
    {
        $user = User::find($actor);

        return $user?->isActive() && $user->email_verified_at !== null && $user->management_version === $op->actor_version
            && $op->authorized_until !== null && CarbonImmutable::parse($op->authorized_until)->isFuture() && CarbonImmutable::parse($op->expires_at)->isFuture()
            && app(WorkspacePolicy::class)->manageMembers($actor, $tenant, $workspace);
    }

    private function summarize(string $id): void
    {
        $q = DB::table('user_csv_rows')->where('operation_id', $id);
        $states = (clone $q)->pluck('state')->all();
        $state = array_intersect(['queued', 'sending'], $states) ? 'processing' : (array_intersect(['uncertain', 'blocked'], $states) ? 'needs_review' : 'completed');
        DB::table('user_csv_operations')->where('id', $id)->update(['state' => $state, 'updated_at' => now()]);
    }

    /** Durable queue recovery: only unclaimed rows, through the live control plane. */
    public function drain(): void
    {
        foreach (DB::table('tenant_memberships')->orderBy('tenant_id')->orderBy('user_id')->cursor() as $member) {
            try {
                app(TenantContext::class)->run($member->user_id, $member->tenant_id, function () use ($member) {
                    foreach (DB::table('workspace_memberships')->where('user_id', $member->user_id)->where('access_status', 'active')->pluck('workspace_id') as $workspace) {
                        if (! app(WorkspacePolicy::class)->manageMembers($member->user_id, $member->tenant_id, $workspace)) {
                            continue;
                        }
                        $this->flags($member->user_id, $workspace);
                        $rows = DB::table('user_csv_rows as r')->join('user_csv_operations as o', 'o.id', '=', 'r.operation_id')->where('o.actor_id', $member->user_id)->where('o.workspace_id', $workspace)->where('o.kind', 'import')->whereIn('o.state', ['queued', 'processing'])->where('o.expires_at', '>', now())->where('r.state', 'queued')->orderBy('r.created_at')->limit(50)->get(['r.id', 'r.operation_id']);
                        foreach ($rows as $row) {
                            SendCsvInvitation::dispatch($member->user_id, $member->tenant_id, $workspace, $row->operation_id, $row->id);
                        }
                    }
                });
            } catch (HttpExceptionInterface $e) {
                if (! in_array($e->getStatusCode(), [403, 404], true)) {
                    throw $e;
                }
            }
        }
    }

    public function send(int $actor, string $tenant, string $workspace, string $operation, string $row): void
    {
        $context = app(TenantContext::class);
        try {
            $envelope = $context->run($actor, $tenant, function () use ($actor, $tenant, $workspace, $operation, $row) {
                $this->flags($actor, $workspace);
                $op = DB::table('user_csv_operations')->where('actor_id', $actor)->where('workspace_id', $workspace)->where('id', $operation)->lockForUpdate()->first();
                if (! $op) {
                    return null;
                }
                $r = DB::table('user_csv_rows')->where('operation_id', $operation)->where('id', $row)->lockForUpdate()->first();
                if (! $r || $r->state !== 'queued') {
                    return null;
                }
                if (! $this->workerAllowed($actor, $tenant, $workspace, $op)) {
                    DB::table('user_csv_rows')->where('id', $row)->update(['state' => 'blocked', 'error' => 'csv_authorization_expired', 'updated_at' => now()]);
                    $this->summarize($operation);

                    return null;
                }
                DB::table('workspaces')->where('id', $workspace)->lockForUpdate()->firstOrFail();
                $data = json_decode(Crypt::decryptString($r->private_content), true, 8, JSON_THROW_ON_ERROR);
                if ($this->existing($workspace, $data['email'])) {
                    DB::table('user_csv_rows')->where('id', $row)->update(['state' => 'already_scoped', 'updated_at' => now()]);
                    $this->summarize($operation);

                    return null;
                }
                $invitation = app(Invitations::class)->prepare($workspace, $data['email']);
                DB::table('user_csv_rows')->where('id', $row)->update(['state' => 'sending', 'invitation_id' => $invitation['id'], 'claimed_at' => now(), 'updated_at' => now()]);

                return $invitation;
            });
        } catch (HttpExceptionInterface $e) {
            if (in_array($e->getStatusCode(), [403, 404], true)) {
                return; // Revoked membership: fail closed; never impersonate the actor.
            }
            throw $e;
        }
        if (! $envelope) {
            return;
        }
        $state = 'sent';
        try {
            // Claim and invitation were committed before SMTP. A crash/timeout is not retried.
            app(Invitations::class)->deliver($envelope['email'], $envelope['token']);
        } catch (\Throwable) {
            $state = 'uncertain'; // No exception text, address or bearer link enters logs.
        }
        try {
            $context->run($actor, $tenant, function () use ($actor, $workspace, $operation, $row, $state) {
                $this->flags($actor, $workspace);
                DB::table('user_csv_rows')->where('operation_id', $operation)->where('id', $row)->where('state', 'sending')->update(['state' => $state, 'error' => $state === 'uncertain' ? 'csv_delivery_uncertain' : null, 'updated_at' => now()]);
                $this->summarize($operation);
            });
        } catch (HttpExceptionInterface $e) {
            if (! in_array($e->getStatusCode(), [403, 404], true)) {
                throw $e;
            }
            // If access was revoked during SMTP, the durable sending claim remains unresolved.
        }
    }

    public function export(?string $workspace, string $delimiter): string
    {
        return DB::transaction(function () use ($workspace, $delimiter) {
            $this->authorize($workspace, true);
            $q = DB::table('users')->when($workspace, fn ($q) => $q->whereIn('id', DB::table('workspace_memberships')->where('workspace_id', $workspace)->select('user_id')));
            abort_if((clone $q)->count() > UserCsvFormat::MAX_EXPORT_ROWS, 422, 'csv_export_bound_exceeded');
            $rows = array_values($q->orderBy('id')->get(['id', 'name', 'email', 'account_status', 'is_operator', 'language'])->map(function ($u) use ($workspace) {
                $role = $workspace ? DB::table('workspace_memberships')->where('workspace_id', $workspace)->where('user_id', $u->id)->value('role') : ($u->is_operator ? 'installation_admin' : 'member');

                return ['name' => (string) $u->name, 'email' => (string) $u->email, 'account_status' => (string) $u->account_status, 'role' => (string) $role, 'language' => (string) ($u->language ?? '')];
            })->all());
            $id = (string) Str::uuid();
            $csv = app(UserCsvFormat::class)->encode($rows, $delimiter);
            $tenant = $workspace ? app(TenantContext::class)->tenantId() : null;
            abort_if(DB::table('user_csv_operations')->where('actor_id', auth()->id())->where('expires_at', '>', now())->count() >= 20, 429, 'csv_operation_limit');
            DB::table('user_csv_operations')->insert(['id' => $id, 'actor_id' => auth()->id(), 'tenant_id' => $tenant, 'workspace_id' => $workspace, 'kind' => 'export', 'state' => 'completed', 'request_hash' => hash('sha256', $csv), 'actor_version' => auth()->user()->management_version, 'private_content' => Crypt::encryptString($csv), 'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()]);
            ManagementEvents::record('users.csv_exported', null, ['operation' => $id, 'rows' => count($rows)], $tenant, $workspace);

            return $id;
        });
    }

    public function download(string $id, ?string $workspace): string
    {
        return DB::transaction(function () use ($id, $workspace) {
            $this->authorize($workspace, true);
            $op = $this->operation($id, $workspace);
            abort_unless($op->kind === 'export' && $op->private_content, 404);
            ManagementEvents::record('users.csv_downloaded', null, ['operation' => $id], $op->tenant_id, $workspace);

            return Crypt::decryptString($op->private_content);
        });
    }
}
