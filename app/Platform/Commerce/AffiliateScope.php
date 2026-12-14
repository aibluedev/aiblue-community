<?php

namespace App\Platform\Commerce;

use App\Platform\Identity\UserDirectory;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Separate installation sales from tenant sales; installation authority grants no tenant access. */
final class AffiliateScope
{
    public function managed(?string $workspace, Closure $action, bool $write = false): mixed
    {
        return DB::transaction(function () use ($workspace, $action, $write) {
            app(UserDirectory::class)->authorize($workspace, $write);
            if ($workspace === null) {
                DB::select("SELECT set_config('platform.affiliate_installation','1',true)");
            } else {
                DB::select("SELECT set_config('platform.affiliate_workspace',?,true)", [$workspace]);
            }

            return $action();
        });
    }

    public function own(Closure $action): mixed
    {
        $user = auth()->user();
        abort_unless($user !== null && $user->isActive() && $user->email_verified_at, 403);

        return DB::transaction(function () use ($action) {
            DB::select("SELECT set_config('platform.affiliate_self',?,true)", [(string) auth()->id()]);

            return $action();
        });
    }

    public function key(?string $workspace): string
    {
        return $workspace ? 'workspace:'.$workspace : 'installation';
    }

    public function table(string $name, ?string $workspace): Builder
    {
        $q = DB::table($name)->where('scope_key', $this->key($workspace));

        return $workspace ? $q->where('tenant_id', app(TenantContext::class)->tenantId())->where('workspace_id', $workspace) : $q->whereNull('tenant_id')->whereNull('workspace_id');
    }

    /** @param array<string,mixed> $values */
    public function insert(string $table, ?string $workspace, array $values): string
    {
        $id = (string) Str::uuid();
        $this->table($table, $workspace)->insert(['id' => $id, 'scope_key' => $this->key($workspace), 'tenant_id' => $workspace ? app(TenantContext::class)->tenantId() : null, 'workspace_id' => $workspace, 'created_at' => now(), 'updated_at' => now(), ...$values]);

        return $id;
    }
}
