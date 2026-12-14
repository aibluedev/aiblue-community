<?php

namespace App\Platform\AI;

use App\Platform\Identity\PlanFoundation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Capability links authorize only a frozen text projection, never the owner's general APIs. */
final class ConversationShares
{
    public function __construct(private Scope $scope) {}

    private function owned(string $w, string $conversation): \stdClass
    {
        return $this->scope->table('ai_conversations', $w)->where('id', $conversation)->where('created_by', app(TenantContext::class)->userId())->where('scoped_execution', false)->whereNull('trashed_at')->firstOrFail();
    }

    public function allowed(string $w): bool
    {
        return (bool) $this->scope->table('ai_share_policies', $w)->where('allow_unlisted', true)->exists();
    }

    public function policy(string $w, bool $allow): void
    {
        Operator::authorize();
        $this->scope->table('ai_share_policies', $w)->updateOrInsert(['workspace_id' => $w, 'tenant_id' => app(TenantContext::class)->tenantId()], ['id' => (string) Str::uuid(), 'allow_unlisted' => $allow, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string,mixed> */
    public function preview(string $w, string $conversation): array
    {
        $c = $this->owned($w, $conversation);
        abort_if($c->managed_workspace, 403, 'managed_conversation_sharing_unavailable');
        abort_if(app(ScopedDrafts::class)->runs($w)->where('conversation_id', $conversation)->exists(), 404);
        abort_if(app(ChatSkillRuntime::class)->conversationIsPrivate($w, $conversation), 422, 'private_skill_conversation_sharing_unavailable');
        // Google-grounded presentation has retention/source restrictions; no durable re-publication.
        abort_if($this->scope->table('ai_runs', $w)->where('conversation_id', $conversation)->where('provider', 'gemini')->where('native_search_requested', true)->exists(), 422, 'grounded_conversation_sharing_unavailable');
        $messages = $this->scope->table('ai_messages', $w)->where('conversation_id', $conversation)->whereIn('role', ['user', 'assistant'])->orderBy('ordinal')->limit(201)->get(['id', 'role', 'content']);
        abort_if($messages->count() > 200 || strlen(Scope::json($messages)) > 262144, 422, 'share_snapshot_limit');

        return ['title' => $c->title, 'messages' => $messages->all(), 'allow_unlisted' => $this->allowed($w), 'shares' => $this->scope->table('ai_conversation_shares', $w)->where('conversation_id', $conversation)->where('created_by', app(TenantContext::class)->userId())->orderByDesc('created_at')->get(['id', 'token', 'audience', 'expires_at', 'revoked_at'])->map(fn ($s) => ['id' => $s->id, 'url' => url('/shared/'.rawurlencode($s->token)), 'audience' => $s->audience, 'expires_at' => $s->expires_at, 'revoked_at' => $s->revoked_at])->all()];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function create(string $w, string $conversation, array $data): array
    {
        app(PlanFoundation::class)->assertAllowed($w, 'sharing');
        $c = $this->owned($w, $conversation);
        $preview = $this->preview($w, $conversation);
        abort_if($data['audience'] === 'unlisted' && ! $this->allowed($w), 403, 'unlisted_sharing_disabled');
        $recipients = [];
        foreach ($data['recipients'] ?? [] as $email) {
            $user = DB::table('users')->where('email', $email)->first();
            abort_unless($user && $this->recipient($w, $c->project_id, $user->id), 422, 'recipient_not_authorized');
            $recipients[] = (int) $user->id;
        }
        abort_if($data['audience'] === 'restricted' && ! $recipients, 422, 'share_recipient_required');
        $messages = array_values(array_filter($preview['messages'], fn ($m) => in_array($m->id, $data['message_ids'], true)));
        abort_unless(count($messages) === count($data['message_ids']), 422, 'share_message_scope_invalid');
        $ctx = app(TenantContext::class);
        $token = rtrim(strtr(base64_encode(Crypt::encryptString(Scope::json(['tenant' => $ctx->tenantId(), 'workspace' => $w, 'owner' => $ctx->userId(), 'nonce' => bin2hex(random_bytes(32))]))), '+/', '-_'), '=');
        $id = $this->scope->insert('ai_conversation_shares', $w, ['project_id' => $c->project_id, 'conversation_id' => $conversation, 'created_by' => $ctx->userId(), 'token_hash' => hash('sha256', $token), 'token' => $token, 'snapshot' => Crypt::encryptString(Scope::json(['title' => $preview['title'], 'messages' => array_map(fn ($m) => ['role' => $m->role, 'content' => $m->content], $messages)])), 'audience' => $data['audience'], 'recipients' => Scope::json($recipients), 'expires_at' => $data['expires_at'] ?? null]);

        return ['id' => $id, 'url' => url('/shared/'.$token)];
    }

    private function recipient(string $w, string $project, int $user): bool
    {
        return (bool) DB::selectOne('SELECT public.platform_project_recipient(?::uuid,?::uuid,?::uuid,?::bigint) AS allowed', [app(TenantContext::class)->tenantId(), $w, $project, $user])->allowed;
    }

    public function revoke(string $w, string $conversation, string $id): void
    {
        $this->owned($w, $conversation);
        $s = $this->scope->table('ai_conversation_shares', $w)->where('conversation_id', $conversation)->where('created_by', app(TenantContext::class)->userId())->where('id', $id)->firstOrFail();
        $this->scope->table('ai_conversation_shares', $w)->where('id', $s->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string,mixed> */
    public function view(string $token, ?int $viewer): array
    {
        try {
            $decoded = base64_decode(strtr($token, '-_', '+/'), true);
            abort_unless(is_string($decoded), 404);
            $locator = Scope::decode(Crypt::decryptString($decoded));
        } catch (\Throwable) {
            abort(404);
        }

        // The authenticated capability is validated BEFORE deriving its issuer's tenant scope.
        // No issuer credentials/session are installed and only this read-only projection is returned.
        return app(TenantContext::class)->run((int) $locator['owner'], $locator['tenant'], function () use ($locator, $token, $viewer) {
            $w = $locator['workspace'];
            $s = $this->scope->table('ai_conversation_shares', $w)->where('token_hash', hash('sha256', $token))->where('created_by', $locator['owner'])->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->firstOrFail();
            if ($s->audience === 'unlisted') {
                abort_unless($this->allowed($w), 404);
            } else {
                abort_unless($viewer && ($viewer === (int) $s->created_by || in_array($viewer, json_decode($s->recipients, true), true)), 403);
                abort_unless($this->recipient($w, $s->project_id, $viewer), 403);
            }

            return Scope::decode(Crypt::decryptString($s->snapshot));
        });
    }
}
