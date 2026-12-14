<?php

namespace App\Platform\AI;

use App\Contracts\HostedGatewayPolicy;
use App\Contracts\RegulatoryContext;
use App\Infrastructure\AI\StreamBudget;
use App\Platform\Credits\CreditEngine;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class Runtime
{
    public function __construct(private Scope $scope, private Provider $provider, private Profiles $profiles, private Credentials $credentials) {}

    /** Publish once, only after the generation dispatch authorization.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function publishEvidence(string $w, string $id, array $snapshot): void
    {
        $this->event($w, $id, 'context.supplied', ['documents' => $snapshot['document_analysis'] ?? [], 'analysis_verified' => false]);
        foreach ($snapshot['evidence'] as $item) {
            $this->event($w, $id, 'citation.added', ['kind' => 'document', ...array_intersect_key($item, ['native_document' => true]), 'source_version' => $item['source_version'], 'chunk_id' => $item['chunk_id'], 'page' => $item['page'], 'title' => $item['title'], 'coverage' => $item['coverage'], 'purpose' => $item['purpose'] ?? 'legacy_evidence', 'meaning' => 'supplied_context_not_proof_of_analysis']);
        }
    }

    public function execute(int $principal, string $tenant, string $w, string $id, ?int $workerTimeLimit = null): void
    {
        $context = app(TenantContext::class);
        $within = fn (Closure $fn) => $context->run($principal, $tenant, fn () => $context->accountingRun($id, $fn));
        $start = microtime(true);
        $run = $within(function () use ($w, $id, $workerTimeLimit) {
            $r = $this->scope->table('ai_runs', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($r->principal_id === app(TenantContext::class)->userId(), 404);
            if ($r->state !== 'queued') {
                $this->recoverExpiredLease($w, $r);

                return null;
            }
            if ($workerTimeLimit !== null) {
                $plain = Crypt::decryptString($r->snapshot);
                abort_unless(hash_equals($r->snapshot_digest, hash('sha256', $plain)), 422);
                $frozen = Scope::decode($plain);
                $window = EvaluationWindow::restore($frozen['limits']['execution_window'] ?? null, $r->provider, $frozen['model']['id']);
                // The isolated long-window harness executes directly; ordinary workers must not kill an accepted request.
                if (! EvaluationWindow::usesQueue($window) || $window['run_seconds'] >= $workerTimeLimit) {
                    return null;
                }
            }
            if ($this->interrupted($w, $r)) {
                $this->finish($w, $id, 'cancelled');

                return null;
            }
            $this->scope->table('ai_runs', $w)->where('id', $id)->update(['state' => 'running', 'lease_until' => now()->addMinutes(5)]);
            $this->event($w, $id, 'run.started', []);
            $metrics = Scope::decode($r->metrics);
            $metrics['queue_ms'] = max(0, (microtime(true) - ($metrics['queued_at_unix'] ?? strtotime($r->created_at))) * 1000);
            $this->scope->table('ai_runs', $w)->where('id', $id)->update(['metrics' => Scope::json($metrics)]);

            return $r;
        });
        if (! $run) {
            return;
        }
        try {
            new StreamBudget; // Validate trusted resource policy before counting or generation.
            $plain = Crypt::decryptString($run->snapshot);
            abort_unless(hash_equals($run->snapshot_digest, hash('sha256', $plain)), 422);
            $snapshot = Scope::decode($plain);
            $within(function () use ($w, $id, $snapshot): void {
                $hold = $this->scope->table('ai_holds', $w)->where('run_id', $id)->firstOrFail();
                abort_unless((bool) ($hold->managed_gateway ?? false) === Credentials::managedSnapshot($snapshot), 403, 'credential_source_changed');
            });
            $window = EvaluationWindow::restore($snapshot['limits']['execution_window'] ?? null, $snapshot['provider'], $snapshot['model']['id']);
            if ($window['lease_seconds'] > 300) {
                $within(function () use ($w, $id, $window) {
                    $this->scope->table('ai_runs', $w)->where('id', $id)->where('state', 'running')->update(['lease_until' => now()->addSeconds($window['lease_seconds'])]);
                });
            }
            $request = $snapshot['request'];
            app(SkillContext::class)->assertSnapshot($snapshot);
            app(ContextEngine::class)->assertSnapshot($snapshot);
            $within(function () use ($w, $run, $snapshot) {
                app(WorkspaceContext::class)->assertSnapshot($w, $snapshot);
                app(ProjectContext::class)->assertSnapshot($w, $run->project_id, $snapshot);
                if (isset($snapshot['regulatory_governance'])) {
                    abort_unless(app()->bound(RegulatoryContext::class), 403, 'regulatory_configuration_changed');
                    app(RegulatoryContext::class)->assertCurrent($w, $run->project_id, $snapshot['regulatory_governance']);
                }
                app(Memories::class)->assertSnapshot($w, $run->project_id, $snapshot);
                app(ConversationContinuity::class)->assertSnapshot($w, $run->project_id, $snapshot);
            });
            $guarded = isset($snapshot['scoped_draft']) || isset($snapshot['scoped_execution']) || config('ai.serialized_request_guard');
            for ($step = 1; $step <= $snapshot['limits']['steps']; $step++) {
                abort_if(microtime(true) - $start >= $window['run_seconds'], 422, 'execution_time_limit');
                $prepared = $within(function () use ($w, $id, $snapshot, $request, $step) {
                    $r = $this->scope->get('ai_runs', $w, $id);
                    if ($this->interrupted($w, $r)) {
                        $this->finish($w, $id, 'cancelled');

                        return null;
                    }
                    app(Projects::class)->assertActive($w, $r->project_id);
                    if (isset($snapshot['scoped_execution'])) {
                        app(ScopedExecutions::class)->assertDispatch($w, $r, $snapshot);
                    }
                    if (Credentials::managedSnapshot($snapshot)) {
                        abort_unless(config('ai.serialized_request_guard') && app()->bound(HostedGatewayPolicy::class), 503, 'hosted_gateway_unavailable');
                        app(HostedGatewayPolicy::class)->assertCurrent($w, $r->project_id, $snapshot['hosted_gateway'], $step);
                    }
                    if (isset($snapshot['routing'])) {
                        app(CoreAuto::class)->assertLive($w, $r->project_id, $snapshot['routing']);
                    }
                    app(PlanFoundation::class)->assertAllowed($w, 'chat');
                    app(Knowledge::class)->conversation($w, $r->project_id, $r->conversation_id, scoped: isset($snapshot['scoped_execution']));
                    app(Knowledge::class)->authorizeEvidence($w, $r->project_id, $r->conversation_id, $snapshot['evidence'], scoped: isset($snapshot['scoped_execution']));
                    app(WorkspaceContext::class)->assertSnapshot($w, $snapshot);
                    app(ProjectContext::class)->assertSnapshot($w, $r->project_id, $snapshot);
                    app(ChatSkillRuntime::class)->assertCurrent($w, $r->project_id, $snapshot);
                    app(ChatCrm::class)->assertRecord($w, $r->project_id, $snapshot);
                    if (isset($snapshot['regulatory_governance'])) {
                        abort_unless(app()->bound(RegulatoryContext::class), 403, 'regulatory_configuration_changed');
                        app(RegulatoryContext::class)->assertCurrent($w, $r->project_id, $snapshot['regulatory_governance']);
                    }
                    app(Memories::class)->assertSnapshot($w, $r->project_id, $snapshot);
                    app(ConversationContinuity::class)->assertSnapshot($w, $r->project_id, $snapshot);
                    $this->profiles->packages($w, $snapshot['configuration']);
                    $model = $this->credentials->model($w, $snapshot['model']['id'], $snapshot['provider'] ?? 'openai', Credentials::managedSnapshot($snapshot));
                    $compatible = [...$model, 'max_output_tokens' => $snapshot['model']['max_output_tokens'], 'context_tokens' => $snapshot['model']['context_tokens']];
                    abort_unless($compatible === $snapshot['model'] && $model['max_output_tokens'] >= $request['output_limit'] && $model['context_tokens'] >= $snapshot['model']['context_tokens'], 422, 'model_policy_changed');
                    $model = $snapshot['model'];
                    $effective = app(CoreRuntime::class)->instructions($w, $r->project_id, $snapshot['core'] ?? null, $request['instructions']);
                    if (isset($snapshot['evidence_integrity'])) {
                        $recomputed = app(EvidenceIntegrity::class)->manifest($snapshot['evidence'], $snapshot['document_analysis'], $snapshot['history_message_count'], $snapshot['evidence_integrity']['version'] ?? 1, $snapshot['workspace_context'] ?? null, $snapshot['project_context'] ?? null, $snapshot['memory_context'] ?? null);
                        abort_unless(Scope::json($recomputed) === Scope::json($snapshot['evidence_integrity']), 422, 'document_evidence_manifest_integrity_failed');
                        $effective = app(EvidenceIntegrity::class)->apply($effective, $recomputed);
                    }
                    if (isset($snapshot['effective_instruction_sha256'])) {
                        abort_unless(hash_equals($snapshot['effective_instruction_sha256'], hash('sha256', $effective)), 422, 'effective_runtime_integrity_failed');
                    }
                    if (isset($request['reasoning'])) {
                        abort_unless(Reasoning::resolve($request['provider'], $request['model'], $request['reasoning']['selection']) === $request['reasoning'], 422, 'reasoning_capability_changed');
                    }
                    $effectiveRequest = [...$request, 'instructions' => $effective];
                    if (isset($snapshot['runtime_manifest'])) {
                        abort_unless(hash_equals($snapshot['runtime_manifest']['effective_sha256'], hash('sha256', $effective)), 422, 'runtime_section_integrity_failed');
                        $effectiveRequest['execution_manifest'] = $snapshot['runtime_manifest'];
                    }
                    // Provider may tokenize differently; byte count plus output is a conservative local bound.
                    abort_unless($request['output_limit'] <= $model['max_output_tokens'], 422, 'chat_response_limit_exceeds_administrator_policy');
                    if (! Reservations::requiresCount($r->reservation_policy)) {
                        app(ContextBudget::class)->assertFits(app(ContextBudget::class)->measure($effectiveRequest, [...$model, 'max_output_tokens' => $request['output_limit']]), 'continuation_context_limit');
                    }
                    $connection = $this->credentials->gatewayConnection($w, $snapshot['provider'] ?? 'openai', $snapshot['hosted_gateway'] ?? null);

                    return ['request' => $effectiveRequest, 'key' => $connection['key'], 'connection' => $connection, 'policy' => $r->reservation_policy, 'scoped_draft' => isset($snapshot['scoped_draft'])];
                });
                if (! $prepared) {
                    return;
                }
                if ($guarded && Reservations::requiresCount($prepared['policy'])) {
                    $prepared['request']['dispatch_context'] = $within(fn () => app(DispatchClaims::class)->prepare($w, $id, 'count', $step));
                }
                // Counting runs outside tenant transactions. A count never starts generation.
                $count = Reservations::requiresCount($prepared['policy']) ? app(InputAdmission::class)->count($prepared['key'], $prepared['request']) : null;
                if ($count) {
                    $within(fn () => $this->event($w, $id, 'reservation.counted', $count));
                    if ($count['required_units'] > $snapshot['model']['context_tokens']) {
                        $within(fn () => $this->event($w, $id, 'context.rejected', ['input_count' => $count['input_tokens'], 'count_basis' => $count['basis'], 'output_allowance' => $request['output_limit'], 'configured_context' => $snapshot['model']['context_tokens'], 'generation_started' => false, 'step' => $step]));
                        abort(422, $step === 1 && ! empty($snapshot['document_analysis']) ? 'document_input_count_exceeds_model_context' : 'continuation_context_limit');
                    }
                }
                abort_if(microtime(true) - $start >= $window['run_seconds'], 422, 'execution_time_limit');
                $attempt = $within(function () use ($w, $id, $snapshot, $prepared, $count, $step, $guarded) {
                    $r = $this->scope->table('ai_runs', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
                    app(WorkspaceContext::class)->assertSnapshot($w, $snapshot);
                    app(ProjectContext::class)->assertSnapshot($w, $r->project_id, $snapshot);
                    app(ChatSkillRuntime::class)->assertCurrent($w, $r->project_id, $snapshot);
                    app(ChatCrm::class)->assertRecord($w, $r->project_id, $snapshot);
                    if (isset($snapshot['regulatory_governance'])) {
                        abort_unless(app()->bound(RegulatoryContext::class), 403, 'regulatory_configuration_changed');
                        app(RegulatoryContext::class)->assertCurrent($w, $r->project_id, $snapshot['regulatory_governance']);
                    }
                    app(Memories::class)->assertSnapshot($w, $r->project_id, $snapshot);
                    app(ConversationContinuity::class)->assertSnapshot($w, $r->project_id, $snapshot);
                    $this->profiles->packages($w, $snapshot['configuration']);
                    if ($this->interrupted($w, $r)) {
                        $this->finish($w, $id, 'cancelled');

                        return null;
                    }
                    if (isset($snapshot['routing'])) {
                        app(CoreAuto::class)->assertLive($w, $r->project_id, $snapshot['routing']);
                    }
                    $connection = $this->credentials->gatewayConnection($w, $snapshot['provider'], $snapshot['hosted_gateway'] ?? null);
                    abort_unless(hash_equals($connection['fingerprint'], $prepared['connection']['fingerprint']), 409, 'model_policy_changed');
                    $current = $this->credentials->model($w, $snapshot['model']['id'], $snapshot['provider'], Credentials::managedSnapshot($snapshot));
                    $compatible = [...$current, 'max_output_tokens' => $snapshot['model']['max_output_tokens'], 'context_tokens' => $snapshot['model']['context_tokens']];
                    abort_unless($compatible === $snapshot['model'] && $current['max_output_tokens'] >= $prepared['request']['output_limit'] && $current['context_tokens'] >= $snapshot['model']['context_tokens'], 422, 'model_policy_changed');
                    if ($count) {
                        abort_unless($count['required_units'] <= $snapshot['model']['context_tokens'], 422, 'continuation_context_limit');
                    }
                    // Counting can take time. Recheck before reserving for generation.
                    if ($count || ! $guarded) {
                        app(Knowledge::class)->authorizeEvidence($w, $r->project_id, $r->conversation_id, $snapshot['evidence'], scoped: isset($snapshot['scoped_execution']));
                    }
                    $required = $r->reservation_policy === Reservations::COUNTED ? $count['required_units'] : ($snapshot['limits']['reservation_plan']['per_attempt_units'] ?? null);
                    if (Reservations::perAttempt($r->reservation_policy)) {
                        app(Reservations::class)->ensure($w, $r, $required);
                    }

                    $attemptId = $this->scope->insert('ai_attempts', $w, ['reserved_units' => Reservations::perAttempt($r->reservation_policy) ? $required : null, 'credential_fingerprint' => $connection['fingerprint'], 'run_id' => $id, 'step' => $step, 'fence' => (string) Str::uuid(), 'state' => 'sending']);
                    $credits = app(CreditEngine::class);
                    if ($e = $credits->forRun($w, $id)) {
                        $credits->reserve($w, $e->id, (string) $step, $required ?? 0, $prepared['request']['output_limit'], $r->reservation_policy === Reservations::COUNTED, $attemptId);
                    }

                    if ($step === 1 && ! $guarded) {
                        $this->publishEvidence($w, $id, $snapshot);
                    }

                    return $attemptId;
                });
                if (! $attempt) {
                    return;
                }
                if ($guarded) {
                    $prepared['request']['dispatch_context'] = $within(fn () => app(DispatchClaims::class)->prepare($w, $id, 'generation', $step, $attempt));
                }
                $prepared['attempt'] = $attempt;
                $prepared['request']['execution_window'] = $window;
                $prepared['request']['transport_timeout_seconds'] = min($window['provider_seconds'], max(1, (int) ($window['run_seconds'] - (microtime(true) - $start))));
                $providerStart = microtime(true);
                $result = $this->provider->execute($prepared['key'], $prepared['request'],
                    function (string $type, array $data) use ($within, $w, $id, $prepared, $providerStart) {
                        $within(function () use ($w, $id, $prepared, $type, $data, $providerStart) {
                            $r = $this->scope->table('ai_runs', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
                            abort_unless(in_array($r->state, ['running', 'cancelling'], true) && now()->lessThan($r->lease_until), 409);
                            if (in_array($type, ['provider.diagnostic', 'provider.request.configured', 'runtime.delivery.attested'], true)) {
                                $this->event($w, $id, $type, $data);

                                return;
                            }
                            if ($type === 'provider.receipt' && (($r->provider === 'anthropic' && ($data['protocol'] ?? null) === 'Messages/2026-10-21') || ($r->provider === 'gemini' && ($data['protocol'] ?? null) === 'GenerateContent/v1beta') || (in_array($r->provider, ['openai', 'xai'], true) && ($data['protocol'] ?? null) === 'Responses/v1'))) {
                                // A verified terminal usage receipt survives later local delivery failures.
                                $this->settle($w, $id, $prepared['attempt'], $data['usage'], 'provider_reported');
                                $this->scope->table('ai_attempts', $w)->where('id', $prepared['attempt'])->update(['state' => 'receipt_received', 'usage' => Scope::json($data['usage']), 'response_id' => $data['response_id'] ?? null]);
                                $this->event($w, $id, 'provider.receipt', $data);

                                return;
                            }
                            if ($type === 'provider.accepted') {
                                $this->scope->table('ai_attempts', $w)->where('id', $prepared['attempt'])->update(['response_id' => $data['response_id'], 'state' => 'accepted']);

                                return;
                            }
                            // Freeze user-visible content/citations at the durable stop boundary.
                            // Acceptance/usage may still arrive and must be accounted for separately.
                            if ($r->cancel_requested) {
                                return;
                            }
                            if ($type === 'provider.timing') {
                                $metrics = Scope::decode($r->metrics);
                                $metrics['provider_ttft_ms'] ??= $data['ttft_ms'];
                                $this->scope->table('ai_runs', $w)->where('id', $id)->update(['metrics' => Scope::json($metrics)]);

                                return;
                            }
                            if ($type === 'message.delta') {
                                $metrics = Scope::decode($r->metrics);
                                if (! isset($metrics['first_durable_delta_ms'])) {
                                    $metrics['first_durable_delta_ms'] = round((microtime(true) - $providerStart) * 1000, 2);
                                }
                                abort_if(strlen($r->output) + strlen($data['text']) > (new StreamBudget)->outputBytes, 422, 'response_storage_limit');
                                $this->scope->table('ai_runs', $w)->where('id', $id)->update(['output' => $r->output.$data['text'], 'metrics' => Scope::json($metrics)]);
                            }
                            if ($type === 'citation.added' && ($data['kind'] ?? null) === 'document') {
                                abort_unless(isset($prepared['request']['evidence_manifest']) && app(EvidenceIntegrity::class)->citationAllowed($prepared['request']['evidence_manifest'], $data), 422, 'document_citation_not_supplied');
                            }
                            if ($r->provider === 'gemini' && $r->native_search_requested && (($type === 'citation.added' && ($data['kind'] ?? null) === 'web') || $type === 'search.presentation')) {
                                try {
                                    app(SearchPresentation::class)->append($w, $id, $type, $data);
                                } catch (\Throwable) {
                                    $this->event($w, $id, 'presentation.unavailable', ['provider' => 'gemini', 'reason' => 'local_delivery_storage_unavailable', 'generation_status_unchanged' => true]);
                                }

                                return;
                            }
                            if (! $prepared['scoped_draft'] && in_array($type, ['message.delta', 'citation.added', 'tool.activity', 'search.presentation'], true)) {
                                $this->event($w, $id, $type, $data);
                            }
                        });
                    },
                    fn () => $within(fn () => $this->interrupted($w, $this->scope->get('ai_runs', $w, $id))));
                $continue = $within(function () use ($w, $id, $prepared, $result, $snapshot) {
                    $run = $this->scope->table('ai_runs', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
                    $interrupted = $this->interrupted($w, $run);
                    if (isset($result['diagnostic'])) {
                        $this->event($w, $id, 'provider.diagnostic', $result['diagnostic']);
                    }
                    $recorded = $this->scope->get('ai_attempts', $w, $prepared['attempt']);
                    if ($recorded->state === 'receipt_received' && $this->scope->table('ai_usage', $w)->where('attempt_id', $recorded->id)->exists() && ($result['outcome'] === 'uncertain' || ! isset($result['usage']))) {
                        // A late transport failure cannot erase an already settled terminal receipt.
                        // Output delivery may be incomplete; this is not evidence of unknown usage.
                        $this->finish($w, $id, $interrupted ? 'cancelled' : 'failed', $interrupted ? null : 'local_delivery_after_provider_receipt');

                        return false;
                    }
                    $this->scope->table('ai_attempts', $w)->where('id', $prepared['attempt'])->update(['state' => (! isset($result['usage']) && $result['outcome'] !== 'rejected') ? 'uncertain' : $result['outcome'], 'response_id' => $result['response_id'] ?? null, 'usage' => isset($result['usage']) ? Scope::json($result['usage']) : null]);
                    if ($result['outcome'] === 'uncertain' || (! isset($result['usage']) && $result['outcome'] !== 'rejected')) {
                        $this->credentials->recordGeneration($w, $run->provider, $prepared['request']['model'], $prepared['connection'], $result);
                        $code = $result['code'] ?? 'usage_unknown';
                        if (! $interrupted && $run->provider === 'openai' && isset($result['delivered_text_sha256'])
                            && hash_equals($result['delivered_text_sha256'], hash('sha256', $run->output))
                            && $this->regulatoryCitationConfirmed($snapshot, $run->output)) {
                            $this->persistAssistantMessage($w, $run);
                            $code = RunDelivery::RECEIPT_PENDING;
                        }
                        $this->uncertain($w, $id, $code);

                        return false;
                    }
                    $usage = $result['usage'] ?? ['input_tokens' => 0, 'output_tokens' => 0];
                    $usage['web_search_calls'] = array_key_exists('web_calls', $result) ? $result['web_calls'] : 0;
                    if (isset($result['search_usage'])) {
                        $usage['search_usage'] = $result['search_usage'];
                    }
                    $this->settle($w, $id, $prepared['attempt'], $usage, $result['outcome'] === 'rejected' ? 'provider_rejected' : 'provider_reported');
                    $this->credentials->recordGeneration($w, $this->scope->get('ai_runs', $w, $id)->provider, $prepared['request']['model'], $prepared['connection'], $result);
                    if ($interrupted) {
                        $this->finish($w, $id, 'cancelled');

                        return false;
                    }
                    if (in_array($result['outcome'], ['rejected', 'failed'], true)) {
                        $this->finish($w, $id, 'failed', $result['code'] ?? 'provider_failed');

                        return false;
                    }
                    $reportedModel = $usage['_reported_model'] ?? null;
                    if (isset($snapshot['scoped_execution']) && is_string($reportedModel)
                        && ! in_array($reportedModel, $snapshot['credit_economics']['rate']['response_models'], true)) {
                        $this->finish($w, $id, 'failed', 'scoped_execution_reported_model_mismatch');

                        return false;
                    }
                    if (! $result['calls'] && ! ($result['continue'] ?? false)) {
                        if (! $this->regulatoryCitationConfirmed($snapshot, $run->output)) {
                            $this->finish($w, $id, 'failed', 'regulatory_citation_unconfirmed');

                            return false;
                        }
                        $this->finish($w, $id, 'completed');

                        return false;
                    }

                    if (! app(CreditEngine::class)->canContinue($w, $id)) {
                        $this->finish($w, $id, 'failed', 'credit_accounting_review_required');

                        return false;
                    }

                    return true;
                });
                if (! $continue) {
                    return;
                }
                abort_if($step >= $snapshot['limits']['steps'], 422, 'tool_iteration_limit');
                $results = $within(function () use ($w, $id, $result, $snapshot, $run) {
                    $r = $this->scope->table('ai_runs', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
                    if (isset($snapshot['routing'])) {
                        app(CoreAuto::class)->assertLive($w, $run->project_id, $snapshot['routing']);
                    }
                    app(CoreRuntime::class)->instructions($w, $run->project_id, $snapshot['core'] ?? null, $snapshot['request']['instructions']);
                    abort_if($this->interrupted($w, $r), 409, 'cancel_before_tool');
                    app(Knowledge::class)->conversation($w, $r->project_id, $r->conversation_id, scoped: isset($snapshot['scoped_execution']));
                    $project = $this->scope->get('ai_projects', $w, $run->project_id);
                    $current = $this->profiles->configuration($this->scope->get('ai_profiles', $w, $project->published_profile));
                    abort_if(count($result['calls']) > 1, 422, 'parallel_tools_denied');
                    $outputs = [];
                    foreach ($result['calls'] as $call) {
                        $arguments = json_decode($call['arguments'], false, 16, JSON_THROW_ON_ERROR);
                        abort_unless($arguments instanceof \stdClass && get_object_vars($arguments) === [] && $call['name'] === 'project_context' && in_array('project_context', $snapshot['request']['allowed_tools'], true) && in_array('project_context', $snapshot['configuration']['tools'], true) && in_array('project_context', $current['tools'], true), 403, 'tool_not_authorized');
                        $this->event($w, $id, 'tool.activity', ['tool' => 'project_context', 'status' => 'completed', 'call_id' => $call['id'], 'arguments' => (object) [], 'result' => ['name' => $project->name, 'profile_version' => $snapshot['profile_version']]]);
                        $outputs[] = ['call_id' => $call['id'], 'output' => Scope::json(['name' => $project->name, 'profile_version' => $snapshot['profile_version']])];
                    }

                    return $outputs;
                });
                $request['turns'][] = ['provider' => $snapshot['provider'] ?? 'openai', 'opaque' => $result['continuation'], 'results' => $results];
            }
        } catch (\Throwable $exception) {
            $safeCode = in_array($exception->getMessage(), ['scoped_execution_guard_required', 'scoped_execution_target_changed', 'scoped_execution_closed', 'scoped_execution_profile_changed', 'scoped_execution_source_unavailable', 'scoped_execution_document_changed', 'model_policy_changed', 'assigned_package_unavailable', 'package_digest_mismatch', 'history_source_unavailable', 'history_snapshot_changed', 'history_snapshot_integrity_failed', 'history_role_not_portable', 'context_engine_integrity_failed', 'context_engine_trust_boundary_failed', 'context_engine_current_request_changed', 'skill_requirements_incompatible', 'legacy_skill_reference_context_requires_new_run', 'skill_context_integrity_failed', 'skill_reference_trust_boundary_invalid', 'project_context_source_unavailable', 'project_context_inactive', 'project_context_snapshot_changed', 'regulatory_configuration_changed', 'regulatory_history_sources_changed', 'project_context_factual_missing', 'memory_scope_disabled', 'memory_no_longer_available', 'memory_source_unavailable', 'memory_snapshot_changed', 'memory_context_missing', 'memory_index_requires_rebuild_after_key_rotation', 'document_input_count_exceeds_model_context', 'workspace_context_inactive', 'workspace_context_section_unavailable', 'workspace_context_snapshot_changed', 'workspace_context_instructions_missing', 'workspace_context_factual_missing', 'workspace_context_snapshot_missing', 'workspace_context_schema_unsupported', 'workspace_context_integrity_failed', 'provider_stream_connection_closed', 'provider_stream_read_timeout', 'provider_stream_limit', 'provider_stream_time_limit', 'provider_stream_byte_limit', 'provider_stream_frame_limit', 'provider_stream_event_limit', 'response_storage_limit', 'invalid_stream_resource_policy', 'benchmark_input_ceiling_exceeded', 'serialized_request_integrity_failed', 'legacy_core_binding_pending_license', 'core_license_required', 'core_license_expired_or_revoked', 'core_workspace_not_enabled', 'core_entitlement_or_workspace_policy_changed', 'core_package_outside_license', 'core_production_package_unavailable', 'core_pilot_authorization_required', 'core_pilot_authorization_integrity_failed', 'core_pilot_authorization_scope_invalid', 'core_pilot_authorization_expired', 'core_pilot_authorization_changed', 'core_evaluation_not_permitted_in_production', 'core_auto_configuration_required', 'core_auto_core_required', 'core_auto_grant_invalid', 'core_auto_issuer_required', 'core_auto_policy_or_rights_changed', 'core_auto_production_authorization_required', 'core_entitlement_unavailable', 'core_package_unavailable', 'core_private_storage_unavailable', 'core_package_integrity_failed', 'core_package_version_changed', 'core_binding_changed', 'effective_runtime_integrity_failed', 'continuation_context_limit', 'chat_skill_changed', 'chat_crm_record_changed', 'chat_crm_record_unavailable', 'chat_crm_document_changed', 'chat_crm_document_unavailable', 'skills_workspace_disabled', 'skill_version_disabled', 'skill_version_unavailable', 'tool_not_authorized', 'tool_iteration_limit', 'project_budget_exhausted', 'provider_budget_exhausted', 'reservation_state_invalid', 'input_count_unavailable', 'credit_balance_insufficient', 'credit_request_exceeds_policy_cap', 'credit_native_tool_bound_unavailable', 'credit_rate_components_missing', 'credit_pricing_expired_before_dispatch', 'hosted_gateway_cost_ceiling', 'hosted_gateway_scope_changed'], true) ? $exception->getMessage() : 'execution_policy_or_limit';
            $unsentAttempt = ($exception instanceof DispatchCancelled || $exception instanceof DispatchRefused) ? ($attempt ?? null) : null;
            // Never log exception bodies or provider content. Only trusted, proven-unsent cancellation can release this attempt.
            try {
                $failureClass = $exception instanceof \JsonException ? 'invalid_provider_json' : ($exception instanceof ConnectionException ? 'provider_connection_interrupted' : ($exception instanceof HttpException ? 'policy_or_scope' : 'execution_exception'));
                $within(function () use ($w, $id, $safeCode, $failureClass, $unsentAttempt) {
                    $r = $this->scope->get('ai_runs', $w, $id);
                    if (! in_array($r->state, ['running', 'cancelling'], true)) {
                        return;
                    }
                    if ($unsentAttempt !== null) {
                        $a = $this->scope->get('ai_attempts', $w, $unsentAttempt);
                        if ($a->run_id === $id && $a->state === 'sending' && $a->response_id === null && ! $this->scope->table('ai_usage', $w)->where('attempt_id', $a->id)->exists()) {
                            $this->scope->table('ai_attempts', $w)->where('id', $a->id)->update(['state' => $r->cancel_requested ? 'cancelled_before_dispatch' : 'not_dispatched']);
                            $this->event($w, $id, 'execution.not_dispatched', ['attempt_id' => $a->id, 'reason' => $r->cancel_requested ? 'cancelled_before_dispatch' : 'guard_refused_before_dispatch', 'usage_reported' => false]);
                            $this->finish($w, $id, $r->cancel_requested ? 'cancelled' : 'failed', $r->cancel_requested ? null : 'serialized_request_integrity_failed');
                            app(CreditEngine::class)->releaseNotDispatched($w, $id, $a->id);

                            return;
                        }
                    }
                    $pending = $this->scope->table('ai_attempts', $w)->where('run_id', $id)->whereIn('state', ['sending', 'accepted'])->exists();
                    if ($pending) {
                        $this->event($w, $id, 'execution.failure', ['category' => $failureClass]);
                        $this->uncertain($w, $id, match ($safeCode) {
                            'provider_stream_connection_closed' => 'provider_connection_closed_before_receipt',
                            'provider_stream_read_timeout', 'response_storage_limit' => $safeCode,
                            'provider_stream_limit', 'provider_stream_time_limit' => 'provider_stream_limit',
                            'provider_stream_byte_limit', 'provider_stream_frame_limit', 'provider_stream_event_limit' => 'provider_stream_resource_limit',
                            default => 'execution_interrupted',
                        });
                    } else {
                        $known = $this->scope->table('ai_attempts', $w)->where('run_id', $id)->where('state', 'receipt_received')->exists();
                        $this->finish($w, $id, $r->cancel_requested ? 'cancelled' : 'failed', $known ? 'local_delivery_after_provider_receipt' : $safeCode);
                    }
                });
            } catch (\Throwable) { /* Revoked principals cannot write through stale context. Lease recovery is scoped. */
            }
        } finally {
            try {
                $within(function () use ($w, $id, $start) {
                    $r = $this->scope->get('ai_runs', $w, $id);
                    $metrics = Scope::decode($r->metrics);
                    $metrics['worker_total_ms'] = round((microtime(true) - $start) * 1000, 2);
                    $this->scope->table('ai_runs', $w)->where('id', $id)->update(['metrics' => Scope::json($metrics)]);
                });
            } catch (\Throwable) {
            }
        }
    }

    /** @param array<string, mixed> $data */
    public function event(string $w, string $id, string $type, array $data): void
    {
        $this->scope->table('ai_runs', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
        $sequence = 1 + (int) $this->scope->table('ai_events', $w)->where('run_id', $id)->max('sequence');
        $this->scope->insert('ai_events', $w, ['run_id' => $id, 'sequence' => $sequence, 'type' => $type, 'data' => Scope::json($data)]);
    }

    /** @param array<string, mixed> $usage */
    public function settle(string $w, string $id, string $attempt, array $usage, string $basis): void
    {
        $r = $this->scope->table('ai_runs', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
        if ($this->scope->table('ai_usage', $w)->where('attempt_id', $attempt)->exists()) {
            $this->creditReceipt($w, $id, $attempt, $usage, $basis);

            return;
        }
        $units = (int) ($usage['input_tokens'] ?? -1) + (int) ($usage['output_tokens'] ?? -1);
        abort_unless(isset($usage['input_tokens'], $usage['output_tokens']) && is_int($usage['input_tokens']) && is_int($usage['output_tokens']) && $usage['input_tokens'] >= 0 && $usage['output_tokens'] >= 0 && $units >= 0, 422, 'invalid_usage');
        if (isset($usage['total_tokens'])) {
            abort_unless(is_int($usage['total_tokens']) && $usage['total_tokens'] >= $units, 422, 'invalid_total_usage');
            $units = $usage['total_tokens'];
        }
        $attemptRow = $this->scope->get('ai_attempts', $w, $attempt);
        abort_unless($attemptRow->run_id === $id, 404);
        $this->scope->insert('ai_usage', $w, ['project_id' => $r->project_id, 'run_id' => $id, 'attempt_id' => $attempt, 'units' => $units, 'usage' => Scope::json($usage), 'basis' => $basis]);
        $this->scope->table('ai_projects', $w)->where('id', $r->project_id)->increment('budget_used', $units);
        $hold = $this->scope->table('ai_holds', $w)->where('run_id', $id)->firstOrFail();
        $this->credentials->consumed($w, $hold->provider, $units, (bool) ($hold->managed_gateway ?? false));
        if (Reservations::perAttempt($r->reservation_policy)) {
            app(Reservations::class)->releaseKnown($w, $r, $attemptRow);
        }
        $this->creditReceipt($w, $id, $attempt, $usage, $basis);
        $this->event($w, $id, 'usage.updated', ['tokens' => $units, 'basis' => $basis, 'cost' => null, 'currency' => null]);
    }

    /** Finance failures cannot retroactively change known provider usage into an unknown provider outcome.
     * @param array<string,mixed> $usage */
    private function creditReceipt(string $w, string $run, string $attempt, array $usage, string $basis): void
    {
        $credits = app(CreditEngine::class);
        if (! $credits->forRun($w, $run)) {
            return;
        }
        try {
            DB::transaction(fn () => $credits->receiveRun($w, $run, $attempt, $usage, $basis));
        } catch (\Throwable) {
            $e = $credits->forRun($w, $run);
            $credits->unresolved($w, $e->id, 'accounting_review_required');
            $this->event($w, $run, 'credit.accounting_pending', ['reason' => 'accounting_review_required', 'provider_usage_unchanged' => true]);
        }
    }

    public function finish(string $w, string $id, string $state, ?string $error = null): void
    {
        $r = $this->scope->table('ai_runs', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
        if (in_array($r->state, ['completed', 'cancelled', 'failed'], true)) {
            return;
        }
        $hold = $this->scope->table('ai_holds', $w)->where('run_id', $id)->lockForUpdate()->firstOrFail();
        if ($hold->state === 'held') {
            // Known per-attempt usage already released its units. A zero update
            // would take a project lock after recordGeneration locked the provider.
            if ($hold->units > 0) {
                $this->scope->table('ai_projects', $w)->where('id', $r->project_id)->decrement('budget_reserved', $hold->units);
                $this->credentials->release($w, $hold->provider, $hold->units, (bool) ($hold->managed_gateway ?? false));
            }
            $this->scope->table('ai_holds', $w)->where('id', $hold->id)->update(['state' => 'settled']);
        }
        $credits = app(CreditEngine::class);
        if ($e = $credits->forRun($w, $id)) {
            $credits->close($w, $e->id);
        }
        $state = $r->cancel_requested ? 'cancelled' : $state;
        $this->reviewDocument($w, $r, $state);
        if ($error !== RunDelivery::UNKNOWN_OUTCOME_RESOLVED) {
            $this->persistAssistantMessage($w, $r, $state === 'completed');
        }
        $this->scope->table('ai_runs', $w)->where('id', $id)->update(['state' => $state, 'error_code' => $error, 'lease_until' => null, 'updated_at' => now()]);
        $this->event($w, $id, 'run.'.$state, ['state' => $state, 'error_code' => $error]);
    }

    /** @param array<string, mixed> $snapshot */
    private function regulatoryCitationConfirmed(array $snapshot, string $output): bool
    {
        $regulatory = $snapshot['regulatory_governance'] ?? null;

        return ! ($regulatory['required'] ?? false)
            || array_any($regulatory['citations'], fn ($id) => str_contains($output, '['.$id.']'));
    }

    private function persistAssistantMessage(string $w, \stdClass $run, bool $allowScopedDraft = false): void
    {
        if (! $allowScopedDraft && str_starts_with($run->idempotency_key, ScopedDrafts::KEY_PREFIX)) {
            return;
        }
        if ($run->output !== '' && ! $this->scope->table('ai_messages', $w)->where('run_id', $run->id)->where('role', 'assistant')->exists()) {
            $this->scope->insert('ai_messages', $w, ['conversation_id' => $run->conversation_id, 'run_id' => $run->id, 'role' => 'assistant', 'content' => $run->output]);
        }
    }

    private function reviewDocument(string $w, \stdClass $r, string $state): void
    {
        $frozenJson = Crypt::decryptString($r->snapshot);
        abort_unless(hash_equals($r->snapshot_digest, hash('sha256', $frozenJson)), 422, 'snapshot_integrity_failed');
        $frozen = Scope::decode($frozenJson);
        if (isset($frozen['governance_contract'])) {
            $review = app(DocumentGovernance::class)->check($r->output, $frozen['governance_contract']);
            $review['snapshot_digest'] = $r->snapshot_digest;
            $review['run_outcome'] = $state;
            $this->event($w, $r->id, 'governance.result', $review);
        }
    }

    public function recoverWorkerLease(string $w, string $id): void
    {
        $run = $this->scope->table('ai_runs', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($run->principal_id === app(TenantContext::class)->userId(), 404);
        $this->recoverExpiredLease($w, $run);
    }

    /** Caller holds the run row lock and worker accounting scope. */
    private function recoverExpiredLease(string $w, \stdClass $run): void
    {
        if (! in_array($run->state, ['running', 'cancelling'], true) || ! $run->lease_until || now()->lessThan($run->lease_until)) {
            return;
        }
        $attempt = $this->scope->table('ai_attempts', $w)->where('run_id', $run->id)->orderByDesc('step')->first();
        if ($attempt?->state === 'receipt_received'
            && $this->scope->table('ai_usage', $w)->where('attempt_id', $attempt->id)->exists()
            && $this->scope->table('ai_holds', $w)->where('run_id', $run->id)->where('state', 'held')->where('units', 0)->exists()) {
            $this->finish($w, $run->id, 'failed', 'local_delivery_after_provider_receipt');

            return;
        }
        $this->uncertain($w, $run->id, 'worker_lease_expired');
    }

    public function uncertain(string $w, string $id, string $code): void
    {
        $credits = app(CreditEngine::class);
        if ($e = $credits->forRun($w, $id)) {
            $credits->unresolved($w, $e->id);
        }
        $this->scope->table('ai_runs', $w)->where('id', $id)->update(['state' => 'reconciling', 'error_code' => $code, 'lease_until' => null, 'updated_at' => now()]);
        $this->reviewDocument($w, $this->scope->get('ai_runs', $w, $id), RunDelivery::state('reconciling', $code));
        $this->event($w, $id, 'run.reconciling', ['state' => 'reconciling', 'error_code' => $code, 'hold_retained' => true]);
    }

    /** Epoch mismatch persists across restore; no external request is retried or assumed unbilled. */
    private function interrupted(string $w, \stdClass $run): bool
    {
        $c = $this->scope->get('ai_conversations', $w, $run->conversation_id);
        $interrupted = (bool) $run->cancel_requested || $c->trashed_at !== null || $c->run_epoch !== $run->conversation_epoch || app(Participation::class)->role($w, $run->project_id) === null;
        if ($interrupted && ! $run->cancel_requested) {
            $this->scope->table('ai_runs', $w)->where('id', $run->id)->update(['cancel_requested' => true]);
        }

        return $interrupted;
    }

    public function cancel(string $w, string $id, bool $scoped = false): void
    {
        $r = $this->scope->table('ai_runs', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
        app(Knowledge::class)->conversation($w, $r->project_id, $r->conversation_id, scoped: $scoped);
        abort_unless($r->principal_id === app(TenantContext::class)->userId(), 404);
        if ($r->cancel_requested || ! in_array(RunDelivery::state($r->state, $r->error_code), ['queued', 'running', 'cancelling', 'reconciling'], true)) {
            return;
        }
        $this->scope->table('ai_runs', $w)->where('id', $id)->update(['cancel_requested' => true]);
        $this->persistAssistantMessage($w, $r);
        $this->event($w, $id, 'run.stop_requested', ['display_state' => 'stopped', 'provider_cancellation' => 'cooperative_transport_close', 'usage_may_be_charged' => true]);
        if ($r->state === 'queued') {
            $this->finish($w, $id, 'cancelled');
        } elseif ($r->state !== 'reconciling') {
            $this->scope->table('ai_runs', $w)->where('id', $id)->update(['state' => 'cancelling']);
            $this->event($w, $id, 'run.cancelling', ['state' => 'cancelling']);
        }
    }

    /** Explicit recent-MFA operator resolution; no automatic retry, no assumed zero cost.
     * @param  array<string, mixed>  $usage
     */
    public function reconcile(string $w, string $id, string $attempt, array $usage, string $reason): void
    {
        Operator::authorize();
        $r = $this->scope->table('ai_runs', $w)->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($r->state === 'reconciling', 409);
        $a = $this->scope->get('ai_attempts', $w, $attempt);
        abort_unless($a->run_id === $id, 404);
        abort_unless(in_array($a->state, ['sending', 'accepted', 'uncertain'], true), 409, 'attempt_already_resolved');
        $this->settle($w, $id, $attempt, $usage, 'operator_reviewed');
        $this->scope->table('ai_attempts', $w)->where('id', $attempt)->update(['state' => 'operator_resolved', 'usage' => Scope::json($usage)]);
        $this->event($w, $id, 'reconciliation.recorded', ['operator_id' => app(TenantContext::class)->userId(), 'reason' => $reason]);
        if ($r->error_code === RunDelivery::RECEIPT_PENDING) {
            $this->finish($w, $id, 'completed');

            return;
        }
        $this->finish($w, $id, $r->cancel_requested ? 'cancelled' : 'failed', RunDelivery::UNKNOWN_OUTCOME_RESOLVED);
    }
}
