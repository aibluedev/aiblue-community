<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;

final class ConversationView
{
    public function __construct(private Scope $scope) {}

    /** @return array<string, mixed> */
    public function snapshot(string $w, string $id): array
    {
        $s = $this->scope;
        $conversation = $s->get('ai_conversations', $w, $id);
        app(Knowledge::class)->conversation($w, $conversation->project_id, $id);
        // State/output and the replay cursor must describe the same durable point.
        // Event writers lock the run for update. Keep shared locks until this response snapshot is built.
        $runs = $s->table('ai_runs', $w)->where('conversation_id', $id)->orderBy('created_at')->orderByRaw("(SELECT min(m.ordinal) FROM ai_messages m WHERE m.tenant_id = ai_runs.tenant_id AND m.workspace_id = ai_runs.workspace_id AND m.run_id = ai_runs.id AND m.role = 'user')")->sharedLock()->get(['id', 'state', 'output', 'error_code', 'profile_id', 'metrics', 'provider', 'native_search_requested', 'principal_id']);
        foreach ($runs as $run) {
            $raw = $s->get('ai_runs', $w, $run->id);
            $frozen = Scope::decode(Crypt::decryptString($raw->snapshot));
            if (isset($frozen['scoped_draft']) && ($run->state !== 'completed' || $raw->cancel_requested)) {
                $run->output = '';
            }
            $review = $s->table('ai_events', $w)->where('run_id', $run->id)->where('type', 'governance.result')->orderByDesc('sequence')->first();
            $run->governance = $review ? array_intersect_key(Scope::decode($review->data), array_flip(['delivery', 'codes', 'comprehension_verified'])) : null;
            $run->runtime_mode = ! isset($frozen['core']) ? 'community' : (isset($frozen['runtime_manifest'], $frozen['entitlement_chain']) ? 'core_assembled' : 'core_bound_unattested');
            $run->routing = isset($frozen['routing']) ? array_intersect_key($frozen['routing'], array_flip(['provider', 'model', 'reason', 'policy_version'])) : null;
            $run->chat_skill = isset($frozen['chat_skill']['id']) && (int) $run->principal_id === app(TenantContext::class)->userId()
                ? array_intersect_key($frozen['chat_skill'], array_flip(['id', 'name', 'number', 'scope'])) : null;
            $run->model = $frozen['model']['id'];
            $run->context_overview = app(ContextOverview::class)->frozen($frozen);
            $run->continuity = isset($frozen['conversation_context']) ? ['handoff' => $frozen['conversation_context']['handoff'], 'historical_tools_reexecuted' => false, 'provider_session_state_transferred' => false] : null;
            $run->document_intent = $frozen['document_intent'] ?? null;
            $run->state = RunDelivery::state($raw->state, $raw->error_code);
            $run->error_code = $raw->error_code === RunDelivery::RECEIPT_PENDING ? null : $raw->error_code;
            $run->cancel_requested = (bool) $raw->cancel_requested;
            $run->display_state = $run->cancel_requested ? 'stopped' : $run->state;
            $run->usage_pending = $run->cancel_requested && $s->table('ai_holds', $w)->where('run_id', $run->id)->where('state', 'held')->where('units', '>', 0)->exists();
            $run->last_sequence = (int) $s->table('ai_events', $w)->where('run_id', $run->id)->max('sequence');
        }
        $citations = $s->table('ai_events', $w)->whereIn('run_id', $runs->pluck('id'))->where('type', 'citation.added')->orderBy('created_at')->limit(500)->get()->map(fn ($e) => Scope::decode($e->data));
        $messages = $s->table('ai_messages', $w)->where('conversation_id', $id)->orderBy('ordinal')->get(['id', 'role', 'content', 'run_id']);
        $project = $s->get('ai_projects', $w, $conversation->project_id);

        $attachments = app(Knowledge::class)->attachments($w, $conversation->project_id, $id)->map(function ($source) use ($w, $s) {
            $chunks = $s->table('ai_chunks', $w)->where('source_id', $source->id)->pluck('id');

            return ['id' => $source->id, 'name' => $source->name, 'status' => $source->status, 'coverage' => Scope::decode($source->coverage), 'sent' => $s->table('ai_retrievals', $w)->whereIn('chunk_id', $chunks)->exists()];
        });
        $coverage = $s->table('ai_events', $w)->whereIn('run_id', $runs->pluck('id'))->where('type', 'context.supplied')->orderBy('created_at')->get()->map(fn ($e) => ['run_id' => $e->run_id, ...Scope::decode($e->data)]);

        $activity = $s->table('ai_events', $w)->whereIn('run_id', $runs->pluck('id'))->where('type', 'tool.activity')->orderBy('created_at')->limit(1000)->get()->map(fn ($e) => ['run_id' => $e->run_id, ...array_intersect_key(Scope::decode($e->data), array_flip(['tool', 'status']))]);
        $searchUsage = $s->table('ai_usage', $w)->whereIn('run_id', $runs->pluck('id'))->get(['run_id', 'usage'])->map(fn ($u) => ['run_id' => $u->run_id, ...array_intersect_key(Scope::decode($u->usage), array_flip(['web_search_calls', 'search_usage']))]);
        $presentations = [];
        foreach ($runs as $run) {
            if ($run->provider === 'gemini' && $run->native_search_requested) {
                $delivery = app(SearchPresentation::class)->read($w, $run->id);
                $initiator = (int) $run->principal_id === app(TenantContext::class)->userId();
                $withinHistoryWindow = CarbonImmutable::parse($s->get('ai_runs', $w, $run->id)->created_at)->addYears(2)->isFuture();
                $historyText = $initiator && $withinHistoryWindow ? app(SearchPresentation::class)->historyText($run->output) : '';
                $presentations[] = ['run_id' => $run->id, 'html' => $delivery['html'] ?? null, 'expires_at' => $delivery['expires_at'] ?? null, 'history_text' => $historyText, 'citations' => $delivery['citations'] ?? [], 'delivery_policy_seconds' => SearchPresentation::DELIVERY_SECONDS];
                if (! ($delivery['html'] ?? null)) {
                    $run->output = $historyText;
                    foreach ($messages as $message) {
                        if ($message->run_id === $run->id && $message->role === 'assistant') {
                            $message->content = $historyText;
                        }
                    }
                }
            }
            unset($run->principal_id);
        }

        return ['activity' => $activity, 'searchUsage' => $searchUsage, 'searchPresentations' => $presentations, 'attachments' => $attachments, 'coverage' => $coverage, 'messages' => $messages, 'runs' => $runs, 'citations' => $citations, 'budget' => ['used' => $project->budget_used, 'held' => $project->budget_reserved, 'limit' => $project->budget_limit]];
    }
}
