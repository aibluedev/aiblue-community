<?php

namespace Tests\Fixtures;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Inert records for the PostgreSQL feature test and local browser lab. */
final class PersonalOverviewFixture
{
    /** @param list<int> $daily */
    public static function create(array $daily = [2, 3, 4, 2]): array
    {
        $owner = User::factory()->create(['name' => 'Analytics Member', 'email' => 'analytics-member@example.test']);
        $peer = User::factory()->create(['name' => 'Analytics Peer', 'email' => 'analytics-peer@example.test']);
        $observer = User::factory()->create(['name' => 'No Workspace', 'email' => 'analytics-empty@example.test']);
        $tenant = self::id();
        $otherTenant = self::id();
        $work = self::id();
        $empty = self::id();
        $foreign = self::id();
        DB::table('tenants')->insert([['id' => $tenant, 'name' => 'Analytics Studio'], ['id' => $otherTenant, 'name' => 'Other tenant']]);
        DB::table('workspaces')->insert([
            ['id' => $work, 'tenant_id' => $tenant, 'name' => 'Analytics Studio'],
            ['id' => $empty, 'tenant_id' => $tenant, 'name' => 'Research Sandbox'],
            ['id' => $foreign, 'tenant_id' => $otherTenant, 'name' => 'Hidden workspace'],
        ]);
        foreach ([[$tenant, $work, $owner], [$tenant, $work, $peer], [$tenant, $empty, $owner], [$otherTenant, $foreign, $peer]] as [$t, $w, $user]) {
            DB::table('tenant_memberships')->insertOrIgnore(['tenant_id' => $t, 'user_id' => $user->id, 'role' => 'member']);
            DB::table('workspace_memberships')->insert(['tenant_id' => $t, 'workspace_id' => $w, 'user_id' => $user->id]);
        }

        $scope = ['tenant_id' => $tenant, 'workspace_id' => $work];
        $project = self::id();
        $hidden = self::id();
        foreach ([$project => 'Writing Studio', $hidden => 'Private peer project'] as $id => $name) {
            DB::table('ai_projects')->insert($scope + ['id' => $id, 'name' => $name, 'brand' => '{}']);
        }
        foreach ([[$project, $owner], [$project, $peer], [$hidden, $peer]] as [$id, $person]) {
            DB::table('project_participants')->insert($scope + [
                'id' => self::id(), 'project_id' => $id, 'user_id' => $person->id, 'role' => 'member', 'origin' => 'explicit',
            ]);
        }

        foreach ([[$project, 'github'], [$project, 'google_drive'], [$hidden, 'google_drive']] as [$id, $provider]) {
            DB::table('connector_accounts')->insert($scope + [
                'id' => self::id(), 'project_id' => $id, 'created_by' => $peer->id,
                'provider' => $provider, 'credentials' => 'fixture-private-credential',
                'generation' => self::id(), 'status' => 'connected',
            ]);
        }

        $wallet = self::id();
        $plan = DB::table('foundation_plans')->where('is_free', true)->first();
        DB::table('plan_accounts')->insert($scope + [
            'id' => $wallet, 'user_id' => $owner->id, 'scope_key' => 'workspace:'.$work,
            'plan_id' => $plan->id, 'plan_snapshot' => json_encode($plan, JSON_THROW_ON_ERROR), 'credit_balance' => 2840, 'credit_reserved' => 120,
        ]);

        $now = CarbonImmutable::now('UTC');
        $requests = $attempts = $credits = 0;
        foreach ($daily as $daysAgo => $count) {
            for ($index = 0; $index < $count; $index++) {
                $at = $now->subDays($daysAgo)->subMinutes(25 + $index);
                $provider = ['openai', 'anthropic', 'openai', 'gemini', 'xai'][$index % 5];
                $model = ['gpt-4.1-mini', 'claude-sonnet-4-5', 'gpt-4.1-mini', 'gemini-2.5-flash', 'grok-4'][$index % 5];
                $state = ['completed', 'completed', 'failed', 'running', 'cancelled'][$index % 5];
                $tries = $index % 3 === 0 ? 2 : 1;
                $debit = $index % 4 === 0 || $index % 6 === 0 ? 0 : ($index % 5 + 1) * 3;
                $requests++;
                $attempts += $tries;
                $credits += $debit;
                self::activity($scope, $project, $owner, $at, $state, $provider, $index % 6 === 0 ? null : $model, $tries, $debit, $wallet);
            }
        }
        self::activity($scope, $project, $peer, $now->subMinute(), 'completed', 'private_peer_provider', 'peer-model', 3, 0, null);
        self::activity($scope, $hidden, $owner, $now->subMinute(), 'completed', 'private_project_provider', null, 3, 0, null);
        self::activity($scope, $project, $owner, $now->subDays(95), 'completed', 'old_provider', null, 1, 0, null);

        return compact('owner', 'peer', 'observer', 'tenant', 'work', 'empty', 'foreign', 'requests', 'attempts', 'credits');
    }

    private static function activity(array $scope, string $project, User $user, CarbonImmutable $at, string $state, string $provider, ?string $model, int $attempts, int $credits, ?string $wallet): void
    {
        $projectScope = $scope + ['project_id' => $project];
        $profile = self::id();
        $conversation = self::id();
        $run = self::id();
        DB::table('ai_profiles')->insert($projectScope + ['id' => $profile, 'version' => 1 + DB::table('ai_profiles')->where('project_id', $project)->count(), 'configuration' => '{}', 'digest' => str_repeat('a', 64)]);
        DB::table('ai_conversations')->insert($projectScope + ['id' => $conversation, 'title' => 'Private synthetic title', 'created_by' => $user->id]);
        DB::table('ai_runs')->insert($projectScope + [
            'id' => $run, 'conversation_id' => $conversation, 'profile_id' => $profile, 'principal_id' => $user->id, 'snapshot_digest' => str_repeat('a', 64),
            'idempotency_key' => $run, 'request_hash' => str_repeat('a', 64), 'snapshot' => 'private-runtime-snapshot',
            'provider' => $provider, 'state' => $state, 'metrics' => '{}', 'created_at' => $at,
        ]);
        for ($try = 1; $try <= $attempts; $try++) {
            DB::table('ai_attempts')->insert($scope + [
                'id' => self::id(), 'run_id' => $run, 'step' => $try, 'fence' => self::id(), 'state' => 'receipt_received', 'created_at' => $at->addSeconds($try),
            ]);
        }
        if ($model === null) {
            return;
        }

        $execution = self::id();
        $receipt = self::id();
        $snapshot = json_encode(['provider' => $provider, 'model' => $model, 'debit_enabled' => $credits > 0, 'account_id' => $wallet, 'private' => 'fixture-only secret'], JSON_THROW_ON_ERROR);
        DB::table('credit_executions')->insert($projectScope + [
            'id' => $execution, 'principal_id' => $user->id, 'run_id' => $run, 'snapshot' => $snapshot, 'digest' => hash('sha256', $snapshot), 'created_at' => $at,
        ]);
        if ($credits === 0) {
            return;
        }

        $settledAt = $at->addSeconds(4);
        $entry = self::id();
        DB::table('credit_usage_receipts')->insert($scope + [
            'id' => $receipt, 'execution_id' => $execution, 'attempt_key' => $run, 'receipt_hash' => str_repeat('b', 64),
            'normalized' => '{}', 'quote' => '{}', 'basis' => 'test_fixture', 'created_at' => $settledAt,
        ]);
        DB::table('credit_entries')->insert($scope + [
            'id' => $entry, 'account_id' => $wallet, 'delta' => -$credits, 'balance_after' => 2840, 'reason' => 'Synthetic settlement',
            'idempotency_key' => $run, 'request_hash' => str_repeat('c', 64), 'actor_id' => $user->id, 'kind' => 'provider_usage', 'created_at' => $settledAt,
        ]);
        DB::table('credit_settlements')->insert($scope + [
            'id' => self::id(), 'execution_id' => $execution, 'attempt_key' => $run, 'receipt_id' => $receipt, 'entry_id' => $entry,
            'currency' => 'USD', 'cost_nanos' => 7000, 'sale_nanos' => 12500, 'credits' => $credits, 'debit_enabled' => true, 'created_at' => $settledAt,
        ]);
    }

    private static function id(): string
    {
        return (string) Str::uuid();
    }
}
