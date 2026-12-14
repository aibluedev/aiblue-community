<?php

namespace App\Platform\AI;

use App\Contracts\HostedGatewayPolicy;
use App\Contracts\RegulatoryContext;
use App\Platform\Credits\CreditEngine;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/** A separate once-only transport journal, never a provider acceptance or usage receipt. */
final class DispatchClaims
{
    public function __construct(private Scope $s) {}

    /** Called in the authenticated tenant transaction.
     * @return array<string,mixed> */
    public function prepare(string $w, string $run, string $purpose, int $step, ?string $attempt = null): array
    {
        $r = $this->s->table('ai_runs', $w)->where('id', $run)->lockForUpdate()->firstOrFail();
        if (app(Participation::class)->role($w, $r->project_id) === null) {
            throw new DispatchRefused;
        }
        $ctx = app(TenantContext::class);
        abort_unless($r->principal_id === $ctx->userId() && $r->state === 'running' && in_array($purpose, ['count', 'generation'], true), 403);
        if ($purpose === 'generation') {
            abort_unless(is_string($attempt), 403);
            $a = $this->s->get('ai_attempts', $w, $attempt);
            abort_unless($a->run_id === $run && $a->step === $step && $a->state === 'sending', 403);
        }
        abort_unless($purpose === 'generation' || $attempt === null, 403);
        $attempt ??= (string) Str::uuid();
        $claim = $this->s->insert('ai_dispatch_claims', $w, ['run_id' => $run, 'attempt_id' => $attempt, 'purpose' => $purpose, 'step' => $step, 'snapshot_sha256' => $r->snapshot_digest, 'state' => 'prepared']);
        $plain = Crypt::decryptString($r->snapshot);
        abort_unless(hash_equals($r->snapshot_digest, hash('sha256', $plain)), 422);
        $snapshot = Scope::decode($plain);
        $package = isset($snapshot['core']) ? app(PrivateRuntimePackage::class)->load($snapshot['core']['package_id'])['instructions'] : '';

        return ['credential_fingerprint' => app(Credentials::class)->gatewayConnection($w, $snapshot['provider'], $snapshot['hosted_gateway'] ?? null)['fingerprint'], 'claim_id' => $claim, 'principal' => $ctx->userId(), 'purpose' => $purpose, 'package' => $package, 'identity' => ['tenant_id' => $ctx->tenantId(), 'workspace_id' => $w, 'run_id' => $run, 'attempt_id' => $attempt, 'snapshot_sha256' => $r->snapshot_digest]];
    }

    /** @param array<string,mixed> $descriptor
     * @param array<string,mixed> $metadata */
    public function claim(array $descriptor, array $metadata): bool
    {
        $i = $descriptor['identity'];
        $allowed = ['purpose', 'tenant_id', 'workspace_id', 'run_id', 'attempt_id', 'snapshot_sha256', 'version', 'provider', 'model', 'canonical_payload_sha256', 'serialized_body_sha256', 'serialized_body_bytes', 'effective_sha256', 'effective_bytes', 'package_sha256', 'package_bytes', 'core_included', 'core_occurrences', 'stage'];
        if (array_diff(array_keys($metadata), $allowed) !== [] || array_diff($allowed, array_keys($metadata)) !== []) {
            throw new DispatchRefused;
        }
        foreach ($i as $key => $value) {
            if (($metadata[$key] ?? null) !== $value) {
                throw new DispatchRefused;
            }
        }

        $context = app(TenantContext::class);

        return $context->run($descriptor['principal'], $i['tenant_id'], fn () => $context->accountingRun($i['run_id'], function () use ($descriptor, $metadata, $i) {
            $w = $i['workspace_id'];
            app(Participation::class)->lock($w);
            $r = $this->s->table('ai_runs', $w)->where('id', $i['run_id'])->lockForUpdate()->firstOrFail();
            $row = $this->s->table('ai_dispatch_claims', $w)->where('id', $descriptor['claim_id'])->lockForUpdate()->firstOrFail();
            if (app(Participation::class)->role($w, $r->project_id) === null || $r->principal_id !== $descriptor['principal'] || $r->state !== 'running' || $r->cancel_requested || ! $r->lease_until || now()->greaterThanOrEqualTo($r->lease_until) || $r->snapshot_digest !== $i['snapshot_sha256'] || $row->run_id !== $r->id || $row->attempt_id !== $i['attempt_id'] || $row->purpose !== $descriptor['purpose'] || $row->state !== 'prepared') {
                throw new DispatchRefused;
            }
            if ($row->purpose === 'generation') {
                $a = $this->s->get('ai_attempts', $w, $row->attempt_id);
                if ($a->run_id !== $r->id || $a->state !== 'sending' || $a->response_id !== null) {
                    throw new DispatchRefused;
                }
            }
            app(PlanFoundation::class)->assertAllowed($w, 'chat');
            $plain = Crypt::decryptString($r->snapshot);
            abort_unless(hash_equals($r->snapshot_digest, hash('sha256', $plain)), 422);
            $f = Scope::decode($plain);
            // Optional customer policy is rechecked at the terminal transport boundary.
            app(CreditEngine::class)->assertRunPolicy($w, $r->id, $f['funding_mode'] ?? null);
            try {
                app(Projects::class)->assertActive($w, $r->project_id);
                app(Knowledge::class)->conversation($w, $r->project_id, $r->conversation_id, scoped: isset($f['scoped_execution']));
                app(ScopedDrafts::class)->assertDispatch($w, $r, $f);
                if (isset($f['scoped_execution'])) {
                    app(ScopedExecutions::class)->assertDispatch($w, $r, $f);
                    $wireUnits = $metadata['serialized_body_bytes'] + $f['request']['output_limit'] + $f['limits']['context_budget']['safety_margin'];
                    abort_unless($wireUnits <= $f['model']['context_tokens'], 422, 'scoped_execution_context_limit');
                }
                $hold = $this->s->table('ai_holds', $w)->where('run_id', $r->id)->firstOrFail();
                abort_unless((bool) ($hold->managed_gateway ?? false) === Credentials::managedSnapshot($f), 403, 'credential_source_changed');
                if (Credentials::managedSnapshot($f)) {
                    abort_unless(app()->bound(HostedGatewayPolicy::class), 503, 'hosted_gateway_unavailable');
                    app(HostedGatewayPolicy::class)->assertCurrent($w, $r->project_id, $f['hosted_gateway'], $row->step);
                }
                if (isset($f['auto_step'])) {
                    $step = $f['auto_step'];
                    $project = $this->s->get('ai_projects', $w, $r->project_id);
                    abort_unless($row->step === 1 && $project->published_profile === $step['profile_id'], 403);
                    if (isset($step['access'])) {
                        app(CoreAuto::class)->assertLive($w, $r->project_id, $step['access']);
                        $settings = config('ai.core_auto_preview_projects', [])[$r->project_id] ?? null;
                        abort_unless(app()->environment('testing') && config('ai.core_auto_interactive_preview') === true
                            && is_array($settings) && hash_equals($step['preview_revision'], hash('sha256', Scope::json($settings))), 403);
                        if (! Credentials::managedSnapshot($f)) {
                            $operator = app(Credentials::class)->connection($w, $f['provider']);
                            abort_unless(hash_equals($step['credential_fingerprint'], $operator['fingerprint']), 403);
                        }
                    }
                }
                app(WorkspaceContext::class)->assertSnapshot($w, $f);
                app(ProjectContext::class)->assertSnapshot($w, $r->project_id, $f);
                if (isset($f['regulatory_governance'])) {
                    abort_unless(app()->bound(RegulatoryContext::class), 403, 'regulatory_configuration_changed');
                    app(RegulatoryContext::class)->assertCurrent($w, $r->project_id, $f['regulatory_governance']);
                }
                app(Memories::class)->assertSnapshot($w, $r->project_id, $f);
                app(ConversationContinuity::class)->assertSnapshot($w, $r->project_id, $f);
                app(SkillContext::class)->assertSnapshot($f);
                app(ChatSkillRuntime::class)->assertCurrent($w, $r->project_id, $f);
                app(ChatCrm::class)->assertRecord($w, $r->project_id, $f);
                app(Profiles::class)->packages($w, $f['configuration']);
                app(Knowledge::class)->authorizeEvidence($w, $r->project_id, $r->conversation_id, $f['evidence'], scoped: isset($f['scoped_execution']));
            } catch (\Throwable) {
                // This is the terminal guard before transport, not an uncertain provider outcome.
                throw new DispatchRefused;
            }
            if ($metadata['provider'] !== $f['provider'] || $metadata['model'] !== $f['model']['id'] || $metadata['purpose'] !== $descriptor['purpose'] || $metadata['effective_sha256'] !== $f['effective_instruction_sha256']) {
                throw new DispatchRefused;
            }
            $connection = app(Credentials::class)->gatewayConnection($w, $f['provider'], $f['hosted_gateway'] ?? null);
            $current = app(Credentials::class)->model($w, $f['model']['id'], $f['provider'], Credentials::managedSnapshot($f));
            $compatible = [...$current, 'max_output_tokens' => $f['model']['max_output_tokens'], 'context_tokens' => $f['model']['context_tokens']];
            if ($compatible !== $f['model'] || ! hash_equals($descriptor['credential_fingerprint'], $connection['fingerprint']) || $current['max_output_tokens'] < $f['request']['output_limit'] || $current['context_tokens'] < $f['model']['context_tokens']) {
                throw new DispatchRefused;
            }
            app(CoreRuntime::class)->instructions($w, $r->project_id, $f['core'] ?? null, $f['request']['instructions']);
            $this->s->table('ai_dispatch_claims', $w)->where('id', $row->id)->update(['state' => 'claimed', 'evidence' => Scope::json($metadata), 'updated_at' => now()]);
            $runtime = app(Runtime::class);
            if ($row->purpose === 'generation' && $row->step === 1 && ! isset($f['auto_step'])) {
                $runtime->publishEvidence($w, $r->id, $f);
            }
            $runtime->event($w, $r->id, 'runtime.http.attested', $metadata);

            return true;
        }));
    }

    /** @param array<string,mixed> $descriptor */
    public function countOutcome(array $descriptor, ?int $status, ?int $count): void
    {
        $i = $descriptor['identity'];
        $context = app(TenantContext::class);
        $context->run($descriptor['principal'], $i['tenant_id'], fn () => $context->accountingRun($i['run_id'], function () use ($descriptor, $status, $count, $i) {
            $row = $this->s->get('ai_dispatch_claims', $i['workspace_id'], $descriptor['claim_id']);
            abort_unless($row->purpose === 'count' && $row->state === 'claimed', 409);
            app(Runtime::class)->event($i['workspace_id'], $i['run_id'], $status === null ? 'runtime.count.unresolved' : 'runtime.count.receipt', ['attempt_id' => $i['attempt_id'], 'http_status' => $status, 'input_count' => $count, 'generation_started' => false, 'billed_usage_known' => false, 'not_a_generation_usage_receipt' => true]);
        }));
    }
}
