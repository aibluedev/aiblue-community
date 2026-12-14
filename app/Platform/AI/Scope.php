<?php

namespace App\Platform\AI;

use App\Platform\Participation\ProjectQueries;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class Scope
{
    public function table(string $table, string $workspace): Builder
    {
        $context = app(TenantContext::class);
        $context->authorizeWorkspace($workspace);

        return ProjectQueries::filter(DB::table($table)->where($table.'.tenant_id', $context->tenantId())->where($table.'.workspace_id', $workspace), $table);
    }

    public function get(string $table, string $workspace, string $id): stdClass
    {
        return $this->table($table, $workspace)->where('id', $id)->firstOrFail();
    }

    /** @param array<string, mixed> $values */
    public function insert(string $table, string $workspace, array $values): string
    {
        $id = (string) Str::uuid();
        $this->table($table, $workspace)->insert(['id' => $id, 'tenant_id' => app(TenantContext::class)->tenantId(), 'workspace_id' => $workspace, 'created_at' => now(), 'updated_at' => now(), ...$values]);

        return $id;
    }

    /** @return array<string, mixed> */
    public static function decode(string $value): array
    {
        return json_decode($value, true, 64, JSON_THROW_ON_ERROR);
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
