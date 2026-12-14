<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;

final class Cancellation
{
    public function __construct(private Scope $s) {}

    /** @return array<string,mixed> */
    public function pending(string $w, string $project, string $conversation, string $key): array
    {
        $this->s->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        $c = $this->s->get('ai_conversations', $w, $conversation);
        abort_unless($c->project_id === $project && ! $c->scoped_execution && $c->created_by === app(TenantContext::class)->userId(), 404);
        abort_if(str_starts_with($key, ScopedDrafts::KEY_PREFIX) || str_starts_with($key, ScopedExecutions::KEY_PREFIX)
            || app(ScopedDrafts::class)->runs($w)->where('conversation_id', $conversation)->exists(), 404);
        $q = $this->s->table('ai_stop_intents', $w)->where('principal_id', app(TenantContext::class)->userId())->where('mutation_key', $key);
        $intent = $q->first();
        if ($intent) {
            abort_unless($intent->project_id === $project && $intent->conversation_id === $conversation, 409, 'idempotency_conflict');
        } else {
            $this->s->insert('ai_stop_intents', $w, ['project_id' => $project, 'conversation_id' => $conversation, 'principal_id' => app(TenantContext::class)->userId(), 'mutation_key' => $key]);
        }
        $run = $this->s->table('ai_runs', $w)->where('principal_id', app(TenantContext::class)->userId())->where('idempotency_key', $key)->first();
        if ($run) {
            abort_unless($run->project_id === $project && $run->conversation_id === $conversation, 409, 'idempotency_conflict');

            return $this->active($w, $project, $run->id);
        }

        return ['requested' => true, 'id' => null, 'display_state' => 'stopped', 'usage_pending' => false];
    }

    /** @return array<string,mixed> */
    public function active(string $w, string $project, string $run): array
    {
        abort_unless($this->s->get('ai_runs', $w, $run)->project_id === $project, 404);
        app(Runtime::class)->cancel($w, $run);

        return $this->result($w, $run);
    }

    /** @return array<string,mixed> */
    public function result(string $w, string $run): array
    {
        $r = $this->s->get('ai_runs', $w, $run);
        $held = $this->s->table('ai_holds', $w)->where('run_id', $run)->where('state', 'held')->value('units') ?? 0;

        $state = RunDelivery::state($r->state, $r->error_code);

        return ['id' => $run, 'requested' => (bool) $r->cancel_requested, 'state' => $state, 'cancel_requested' => (bool) $r->cancel_requested, 'display_state' => $r->cancel_requested ? 'stopped' : $state, 'usage_pending' => $r->cancel_requested && $held > 0];
    }

    public function apply(string $w, string $project, string $conversation, string $key, string $run): void
    {
        if ($this->s->table('ai_stop_intents', $w)->where('principal_id', app(TenantContext::class)->userId())->where('project_id', $project)->where('conversation_id', $conversation)->where('mutation_key', $key)->exists()) {
            app(Runtime::class)->cancel($w, $run);
        }
    }
}
