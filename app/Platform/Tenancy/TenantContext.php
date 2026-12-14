<?php

namespace App\Platform\Tenancy;

use App\Models\User;
use App\Policies\WorkspacePolicy;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Context is derived from current membership, never accepted from a payload alone. */
final class TenantContext
{
    private ?string $tenantId = null;

    private ?int $userId = null;

    public function isActive(): bool
    {
        return $this->tenantId !== null && $this->userId !== null;
    }

    public function tenantId(): string
    {
        abort_unless($this->tenantId !== null && $this->userId !== null, 403);
        abort_unless(User::find($this->userId)?->isActive(), 403);
        abort_unless(DB::table('tenant_memberships')->where('tenant_id', $this->tenantId)->where('user_id', $this->userId)->exists(), 403);

        return $this->tenantId;
    }

    public function userId(): int
    {
        $this->tenantId();

        return $this->userId;
    }

    public function run(int $userId, string $tenantId, Closure $callback): mixed
    {
        abort_if($this->tenantId !== null, 403);
        abort_unless(User::find($userId)?->isActive(), 403);
        abort_unless(DB::table('tenant_memberships')->where('tenant_id', $tenantId)->where('user_id', $userId)->exists(), 403);
        try {
            return DB::transaction(function () use ($userId, $tenantId, $callback) {
                $this->tenantId = $tenantId;
                $this->userId = $userId;
                if (DB::getDriverName() === 'pgsql') {
                    DB::select("select set_config('platform.tenant_id', ?, true), set_config('platform.user_id', ?, true)", [$tenantId, (string) $userId]);
                }

                return $callback();
            });
        } finally {
            $this->tenantId = null;
            $this->userId = null;
        }
    }

    /** Trusted scheduler entry for inspecting module work in the same verified context as requests. */
    public function scanActiveMemberships(Closure $work): void
    {
        abort_if($this->tenantId !== null, 403);
        $members = DB::table('tenant_memberships')->select(['user_id', 'tenant_id'])->orderBy('tenant_id')->orderBy('user_id')->cursor();
        foreach ($members as $member) {
            try {
                $this->run($member->user_id, $member->tenant_id, $work);
            } catch (HttpExceptionInterface $error) {
                if (! in_array($error->getStatusCode(), [403, 404], true)) {
                    throw $error;
                }
            }
        }
    }

    public function authorizeWorkspace(string $workspaceId): void
    {
        abort_unless(app(WorkspacePolicy::class)->view($this->userId(), $this->tenantId(), $workspaceId), 404);
    }

    /** Worker-only settlement context. The database verifies immutable run ownership.
     * No controller or reader may enable this capability; dispatch still checks live grants. */
    public function accountingRun(string $run, Closure $callback): mixed
    {
        return $this->accountingCapability('platform.accounting_run', $run, $callback);
    }

    public function accountingOperation(string $operation, Closure $callback): mixed
    {
        return $this->accountingCapability('platform.accounting_operation', $operation, $callback);
    }

    private function accountingCapability(string $setting, string $id, Closure $callback): mixed
    {
        $this->userId();
        abort_unless(Str::isUuid($id), 403);
        $previous = DB::selectOne('SELECT current_setting(?,true) AS id', [$setting])->id;
        $succeeded = false;
        try {
            DB::select('SELECT set_config(?,?,true)', [$setting, $id]);
            $result = $callback();
            $succeeded = true;

            return $result;
        } finally {
            try {
                DB::select('SELECT set_config(?,?,true)', [$setting, $previous ?? '']);
            } catch (\Throwable $cleanup) {
                // An aborted SQL transaction clears SET LOCAL on rollback. Do not
                // replace the original failure with an in_failed_transaction error.
                if ($succeeded) {
                    throw $cleanup;
                }
            }
        }
    }

    public function canManage(): bool
    {
        return app(WorkspacePolicy::class)->manage($this->userId(), $this->tenantId());
    }

    public function authorizeAdmin(): void
    {
        abort_unless($this->canManage(), 403);
    }
}
