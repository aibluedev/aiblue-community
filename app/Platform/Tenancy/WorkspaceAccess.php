<?php

namespace App\Platform\Tenancy;

use App\Policies\WorkspacePolicy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** All resource and infrastructure paths require a verified workspace membership. */
final class WorkspaceAccess
{
    public function __construct(private TenantContext $context) {}

    private function authorizeBrowse(string $workspace): void
    {
        $this->context->authorizeWorkspace($workspace);
        abort_unless(app(WorkspacePolicy::class)->browse($this->context->userId(), $this->context->tenantId(), $workspace), 404);
    }

    /** @return Collection<int, \stdClass> */
    public function records(string $workspace, ?string $query = null): Collection
    {
        $this->authorizeBrowse($workspace);

        return DB::table('workspace_records')->where('tenant_id', $this->context->tenantId())
            ->where('workspace_id', $workspace)
            ->when($query !== null, fn ($builder) => $builder->where('title', 'ilike', '%'.$query.'%'))
            ->orderBy('created_at')->get();
    }

    public function record(string $workspace, string $id): \stdClass
    {
        $this->authorizeBrowse($workspace);
        $record = DB::table('workspace_records')->where('tenant_id', $this->context->tenantId())
            ->where('workspace_id', $workspace)->where('id', $id)->first();
        abort_unless($record !== null, 404);

        return $record;
    }

    public function objectKey(string $workspace, string $id): string
    {
        $this->authorizeBrowse($workspace);
        abort_unless(Str::isUuid($id), 422);

        return 'tenants/'.$this->context->tenantId().'/workspaces/'.$workspace.'/objects/'.$id;
    }

    public function readObject(string $workspace, string $id): string
    {
        $record = $this->record($workspace, $id);
        abort_unless($record->kind === 'object', 404);

        return Storage::disk('local')->get($this->objectKey($workspace, $id));
    }

    public function cacheKey(string $workspace, string $key): string
    {
        $this->context->authorizeWorkspace($workspace);

        return 'tenant:'.$this->context->tenantId().':workspace:'.$workspace.':user:'.$this->context->userId().':'.hash('sha256', $key);
    }

    public function cachedCount(string $workspace): int
    {
        $this->authorizeBrowse($workspace);

        return Cache::remember($this->cacheKey($workspace, 'count'), 30, fn () => $this->records($workspace)->count());
    }
}
