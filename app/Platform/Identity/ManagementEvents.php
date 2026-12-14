<?php

namespace App\Platform\Identity;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Durable local outbox only. No connector, delivery worker or external transmission. */
final class ManagementEvents
{
    /** @param array<string,mixed> $data */
    public static function record(string $type, ?int $user, array $data = [], ?string $tenant = null, ?string $workspace = null, ?string $key = null): string
    {
        if ($tenant !== null) {
            $context = app(TenantContext::class);
            abort_unless($context->tenantId() === $tenant, 403);
            if ($workspace !== null) {
                $context->authorizeWorkspace($workspace);
            }
        } else {
            abort_unless($workspace === null, 403);
        }
        abort_unless($key === null || (strlen($key) >= 1 && strlen($key) <= 100), 422);
        $key ??= (string) Str::uuid();
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        $hash = hash('sha256', json_encode([$type, $user, $tenant, $workspace, $data], JSON_THROW_ON_ERROR));
        $existing = DB::table('management_events')->where('idempotency_key', $key)->first();
        if ($existing) {
            abort_unless(hash_equals($existing->request_hash, $hash), 409, 'event_idempotency_conflict');

            return $existing->id;
        }
        $id = (string) Str::uuid();
        DB::table('management_events')->insertOrIgnore(['id' => $id, 'type' => $type, 'subject_user_id' => $user, 'actor_id' => auth()->id(), 'tenant_id' => $tenant, 'workspace_id' => $workspace, 'idempotency_key' => $key, 'request_hash' => $hash, 'data' => $json, 'created_at' => now()]);

        $stored = DB::table('management_events')->where('idempotency_key', $key)->firstOrFail();
        abort_unless(hash_equals($stored->request_hash, $hash), 409, 'event_idempotency_conflict');

        return $stored->id;
    }
}
