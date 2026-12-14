<?php

namespace App\Platform\AI;

use App\Contracts\RegulatoryContext;
use App\Contracts\ScopedDraftReference;
use App\Contracts\ScopedDraftSource;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Admit a tool-free, source-authorized draft through the host Gateway and usage ledger. */
final class ScopedDrafts
{
    public const TAG = 'ai.scoped-draft-sources';

    // A colon is outside the public Chat idempotency-key alphabet.
    public const KEY_PREFIX = 'scoped-draft:';

    public function __construct(private Scope $scope, private Projects $projects, private Credentials $credentials, private Gateway $gateway) {}

    public function submit(string $w, string $project, ScopedDraftReference $source, string $provider, #[\SensitiveParameter] string $input): string
    {
        $this->assertInput($source, $input);
        $key = self::key($w, $project, $source);

        return DB::transaction(function () use ($w, $project, $source, $provider, $input, $key) {
            // Serialize lookups and creation across principals in this project.
            $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
            $existing = $this->scope->table('ai_runs', $w)->where('project_id', $project)->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                $frozen = $this->authorizeRun($w, $existing);
                abort_unless($frozen->freeze() === $source->freeze() && $existing->provider === $provider, 409, 'scoped_draft_operation_conflict');

                return $existing->id;
            }

            abort_unless(config('ai.serialized_request_guard'), 503, 'scoped_draft_transport_guard_required');
            $this->authorize($w, $project, $source, null);
            ProviderCatalog::validate($provider);
            $target = $this->credentials->metadata($w, $provider);
            abort_unless($target['verified_at'] && $target['spending_enabled'] && is_string($target['default_model']), 422, 'scoped_draft_provider_unavailable');

            $conversation = $this->projects->conversation($w, $project, 'Extension draft');

            return $this->gateway->submit($w, $project, [
                'conversation_id' => $conversation, 'input' => $input, 'provider' => $provider,
                'model' => $target['default_model'], 'web_search' => false, 'response_format' => 'message',
            ], $key, draft: $source)->id;
        });
    }

    public function assertInput(ScopedDraftReference $source, #[\SensitiveParameter] string $input): void
    {
        abort_unless($input !== '' && strlen($input) <= 16_000, 422, 'scoped_draft_input_limit');
        abort_unless(hash_equals($source->contentSha256, hash('sha256', $input)), 422, 'scoped_draft_content_mismatch');
    }

    public static function key(string $w, string $project, ScopedDraftReference $source): string
    {
        return self::KEY_PREFIX.hash('sha256', Scope::json([$w, $project, $source->module, $source->operation]));
    }

    public function authorize(string $w, string $project, ScopedDraftReference $source, ?string $run): void
    {
        $policy = null;
        foreach (app()->tagged(self::TAG) as $candidate) {
            if ($candidate instanceof ScopedDraftSource && $candidate->module() === $source->module) {
                abort_unless($policy === null, 403, 'scoped_draft_source_conflict');
                $policy = $candidate;
            }
        }
        abort_unless($policy !== null, 403, 'scoped_draft_source_unavailable');
        $policy->authorize($w, $project, $source, $run);
    }

    /** @param array<string,mixed> $snapshot */
    public function assertDispatch(string $w, stdClass $run, array $snapshot): void
    {
        if (! isset($snapshot['scoped_draft'])) {
            return;
        }
        abort_unless(config('ai.serialized_request_guard'), 503, 'scoped_draft_transport_guard_required');
        $source = ScopedDraftReference::restore($snapshot['scoped_draft']);
        $index = $snapshot['context_engine']['current_request_index'];
        $input = $snapshot['request']['messages'][$index]['content'];
        abort_unless(hash_equals($source->contentSha256, hash('sha256', $input)), 422, 'scoped_draft_content_mismatch');
        $this->authorize($w, $run->project_id, $source, $run->id);

        // A queued draft admitted without a policy cannot silently acquire or skip a new policy.
        if (! isset($snapshot['regulatory_governance']) && app()->bound(RegulatoryContext::class)) {
            abort_unless(app(RegulatoryContext::class)->select($w, $run->project_id, $input, $snapshot['limits']['context_budget']['remaining_units']) === null, 422, 'regulatory_configuration_changed');
        }
    }

    /** @return array{state:string,output:?string,usage:list<array{id:string,units:int,basis:string}>} */
    public function result(string $w, string $project, ScopedDraftReference $source, string $run): array
    {
        $row = $this->ownedRun($w, $project, $source, $run);
        $usage = $this->scope->table('ai_usage', $w)->where('project_id', $project)->where('run_id', $run)->orderBy('id')->get(['id', 'units', 'basis']);
        $state = $row->cancel_requested ? 'cancelled' : (string) $row->state;
        $output = $state === 'completed' && $row->output !== null ? (string) $row->output : null;
        $entries = array_values($usage->map(fn (stdClass $item) => [
            'id' => (string) $item->id, 'units' => (int) $item->units, 'basis' => (string) $item->basis,
        ])->all());

        return ['state' => $state, 'output' => $output, 'usage' => $entries];
    }

    public function cancel(string $w, string $project, ScopedDraftReference $source, string $run): void
    {
        DB::transaction(function () use ($w, $project, $source, $run): void {
            $this->ownedRun($w, $project, $source, $run);
            app(Runtime::class)->cancel($w, $run);
        });
    }

    public function runs(string $w): Builder
    {
        return $this->scope->table('ai_runs', $w)->where('idempotency_key', 'like', self::KEY_PREFIX.'%');
    }

    public function assertConversationAccess(string $w, string $conversation): void
    {
        $run = $this->runs($w)->where('conversation_id', $conversation)->first();
        if ($run !== null) {
            $this->authorizeRun($w, $run);
        }
    }

    private function ownedRun(string $w, string $project, ScopedDraftReference $source, string $run): stdClass
    {
        $row = $this->runs($w)->where('id', $run)->where('project_id', $project)->firstOrFail();
        $this->assertRunReference($w, $row, $source);

        return $row;
    }

    public function assertRunReference(string $w, stdClass $run, ScopedDraftReference $source): void
    {
        abort_unless($this->authorizeRun($w, $run)->freeze() === $source->freeze(), 404);
    }

    private function authorizeRun(string $w, stdClass $run): ScopedDraftReference
    {
        abort_unless((int) $run->principal_id === app(TenantContext::class)->userId(), 404);
        $plain = Crypt::decryptString($run->snapshot);
        abort_unless(hash_equals($run->snapshot_digest, hash('sha256', $plain)), 422, 'snapshot_integrity_failed');
        $source = ScopedDraftReference::restore(Scope::decode($plain)['scoped_draft']);
        $this->authorize($w, $run->project_id, $source, $run->id);

        return $source;
    }
}
