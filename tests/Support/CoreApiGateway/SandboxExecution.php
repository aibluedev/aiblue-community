<?php

namespace Tests\Support\CoreApiGateway;

use App\Platform\AI\Gateway;
use App\Platform\AI\Reservations;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\Credits\Pricing;
use App\Platform\Participation\Participation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Test-only admission over the platform's existing run and accounting lifecycle. */
final class SandboxExecution
{
    public function __construct(private Scope $scope, private Gateway $gateway, private SandboxAdmission $access) {}

    public function admit(array $grant, string $key, string $input, string $mode, ?string $model): array
    {
        $w = $grant['workspace'];
        $project = $grant['project'];
        $entitlement = $this->authorize($grant);
        $plan = $entitlement['plan'];
        // Same project lock as Gateway::submit. Replay lookup and creation serialize per project.
        $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        $prefix = $this->prefix($grant);
        $key = $prefix.substr(hash('sha256', $key), 0, 48);
        $hash = hash_hmac('sha256', Scope::json([$input, $mode, $model]), config('app.key'));
        $prior = $this->runs($grant)->where('idempotency_key', $key)->first();
        if ($prior) {
            abort_unless(hash_equals($this->audit($w, $prior)['request_digest'], $hash), 409, 'idempotency_conflict');

            return $this->view($grant, $prior->id);
        }

        $overCeiling = false;
        foreach (config('core_api_sandbox.routes', []) as $id => $route) {
            if (($model !== null && $id !== $model) || ! in_array($plan, $route['plans'], true)
                || ! $route['text'] || ! $route['available']) {
                continue;
            }
            [$provider, $selected] = explode(':', $id, 2);
            $this->access->assertRouteFunding($grant, $entitlement, $provider);
            try {
                // Savepoint rolls back conversation, hold, and queued dispatch if the frozen snapshot fails policy.
                return DB::transaction(function () use ($w, $project, $grant, $key, $hash, $input, $mode, $model, $id, $plan, $entitlement, $provider, $selected) {
                    $conversation = $this->scope->insert('ai_conversations', $w, [
                        'project_id' => $project, 'created_by' => $grant['user'], 'title' => 'Sandbox API execution',
                    ]);
                    $run = $this->gateway->submit($w, $project, [
                        'conversation_id' => $conversation,
                        'input' => $input,
                        'provider' => $provider,
                        'model' => $selected,
                        'web_search' => false,
                        'document_mode' => 'retrieve',
                        'max_response_tokens' => 64,
                    ], $key, $grant['api_grant'] ?? null);
                    $snapshot = $this->snapshot($run);
                    $fundingAudit = $this->assertPolicy($snapshot, $grant, $entitlement);
                    app(Runtime::class)->event($w, $run->id, 'gateway.sandbox.admitted', [
                        'request_digest' => $hash, 'routing_mode' => $mode, 'requested_model' => $model,
                        'actual_route' => $id, 'hosted_plan' => $plan, ...$fundingAudit,
                        'policy_version' => $grant['policy_version'],
                    ]);

                    return $this->view($grant, $run->id);
                });
            } catch (HttpExceptionInterface $error) {
                if ($error->getMessage() === 'route_cost_ceiling_exceeded') {
                    $overCeiling = true;

                    continue;
                }
                if ($error->getMessage() !== 'model_not_permitted_by_profile') {
                    throw $error;
                }
            }
        }

        abort(422, $overCeiling ? 'route_cost_ceiling_exceeded' : 'no_permitted_route');
    }

    public function view(array $grant, string $id): array
    {
        $this->authorize($grant);
        $w = $grant['workspace'];
        $run = $this->runs($grant)->where('id', $id)->where('idempotency_key', 'like', $this->prefix($grant).'%')->firstOrFail();
        $audit = $this->audit($w, $run);
        $receipts = $this->scope->table('ai_usage', $w)->where('run_id', $id)->get();
        $usage = $receipts->isEmpty() ? null : ['input_tokens' => 0, 'output_tokens' => 0, 'total_tokens' => 0, 'basis' => 'simulated_provider_reported'];
        foreach ($receipts as $receipt) {
            $tokens = Scope::decode($receipt->usage);
            $usage['input_tokens'] += $tokens['input_tokens'];
            $usage['output_tokens'] += $tokens['output_tokens'];
            $usage['total_tokens'] += $receipt->units;
        }
        $text = $run->state === 'completed' ? $this->scope->table('ai_messages', $w)->where('run_id', $id)->where('role', 'assistant')->value('content') : null;

        return [
            'id' => $id, 'state' => $run->state, 'model' => $audit['actual_route'],
            'routing_mode' => $audit['routing_mode'], 'funding_scope' => $audit['funding_scope'],
            'output' => $text,
            'usage' => $usage,
        ];
    }

    private function authorize(array $grant): array
    {
        $entitlement = $this->access->activeEntitlement($grant['tenant']);
        abort_unless(($entitlement['plan'] ?? null) === 'hosted.standard', 403, 'hosted_access_revoked');
        app(Participation::class)->authorize($grant['workspace'], $grant['project']);

        return $entitlement;
    }

    private function runs(array $grant): Builder
    {
        return $this->scope->table('ai_runs', $grant['workspace'])->where('project_id', $grant['project'])->where('principal_id', $grant['user']);
    }

    private function prefix(array $grant): string
    {
        return 'abg:'.substr($grant['digest'], 0, 28);
    }

    private function audit(string $workspace, stdClass $run): array
    {
        return Scope::decode($this->scope->table('ai_events', $workspace)->where('run_id', $run->id)
            ->where('type', 'gateway.sandbox.admitted')->firstOrFail()->data);
    }

    private function snapshot(stdClass $run): array
    {
        $plain = Crypt::decryptString($run->snapshot);
        abort_unless(hash_equals($run->snapshot_digest, hash('sha256', $plain)), 409, 'snapshot_integrity_failed');

        return Scope::decode($plain);
    }

    private function assertPolicy(array $snapshot, array $grant, array $entitlement): array
    {
        abort_unless(($snapshot['core']['package_id'] ?? null) === 'sandbox-runtime'
            && $snapshot['request']['allowed_tools'] === ($grant['allowed_tools'] ?? []) && $snapshot['request']['web_search'] === false
            && $snapshot['configuration']['knowledge'] === false
            && $snapshot['configuration']['models'] !== []
            && $snapshot['history_message_count'] === 0
            && $snapshot['limits']['reservation_plan']['policy'] === Reservations::POLICY, 422, 'execution_rejected');
        $funding = $snapshot['credit_economics'];
        $audit = $this->access->auditFunding($funding, $grant, $entitlement);
        abort_unless(($funding['rate']['synthetic'] ?? false)
            && $funding['policy']['currency'] === $grant['cost_currency'], 422, 'funding_scope_mismatch');
        $providerCost = $funding;
        $providerCost['policy']['rounding'] = 'ceil';
        $quote = app(Pricing::class)->reserve($providerCost, $snapshot['limits']['reserved_tokens'],
            $snapshot['request']['output_limit'], false, false, $funding['api']);
        abort_if(bccomp($quote['cost_nanos'], $grant['cost_ceiling_nanos'], 0) > 0, 422, 'route_cost_ceiling_exceeded');

        return $audit;
    }
}
