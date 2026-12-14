<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class Conversations
{
    public function __construct(private Scope $scope) {}

    /** @return list<array{id:string,title:string,project_id:string,pinned:bool,trashed_at:?string}> */
    public function listing(string $w, string $project, bool $trash = false): array
    {
        return $this->page($w, $project, $trash, '', 1, 100)['conversations'];
    }

    /** The active sidebar item follows the same owner/started/history boundary.
     * @return array{id:string,title:string,project_id:string,pinned:bool}|null */
    public function current(string $w, string $project, string $conversation): ?array
    {
        $row = $this->query($w, $project, false, '')->where('id', $conversation)->first(['id', 'title', 'project_id']);
        if (! $row) {
            return null;
        }
        $pinned = $this->scope->table('ai_conversation_preferences', $w)->where('conversation_id', $conversation)->where('created_by', app(TenantContext::class)->userId())->value('pinned');

        return ['id' => $row->id, 'title' => $row->title, 'project_id' => $row->project_id, 'pinned' => (bool) $pinned];
    }

    private function query(string $w, ?string $project, bool $trash, string $search): Builder
    {
        $user = app(TenantContext::class)->userId();
        // Workspace/project access never grants discovery of another user's private chats.
        $q = $this->scope->table('ai_conversations', $w)->where('created_by', $user)->where('scoped_execution', false)
            ->whereNotExists(app(ScopedDrafts::class)->runs($w)->selectRaw('1')->whereColumn('conversation_id', 'ai_conversations.id'));
        if ($project !== null) {
            $this->scope->get('ai_projects', $w, $project);
            $q->where('project_id', $project);
        } else {
            $q->whereExists(app(Projects::class)->active($w)->selectRaw('1')
                ->whereColumn('ai_projects.id', 'ai_conversations.project_id'));
        }
        $trash ? $q->whereNotNull('trashed_at') : $q->whereNull('trashed_at');
        if (! $trash) {
            // Preserve private attachment drafts and legacy empty records; only started chats enter history/counts.
            $q->whereExists($this->scope->table('ai_messages', $w)->selectRaw('1')->whereColumn('conversation_id', 'ai_conversations.id')->where('role', 'user'));
        }
        if ($search !== '') {
            $q->where('title', 'ilike', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%');
        }

        return $q;
    }

    /** Explicit null project is used only by authorized all-chats callers.
     * @return array{conversations:list<array{id:string,title:string,project_id:string,project_name:string,pinned:bool,trashed_at:?string}>,scope:array<string,mixed>} */
    public function page(string $w, ?string $project, bool $trash = false, string $search = '', int $page = 1, int $perPage = 20): array
    {
        $q = $this->query($w, $project, $trash, $search);
        $total = (clone $q)->count();
        $user = app(TenantContext::class)->userId();
        $pins = $this->scope->table('ai_conversation_preferences', $w)->selectRaw('1')->whereColumn('conversation_id', 'ai_conversations.id')->where('created_by', $user)->where('pinned', true);
        $pinned = (clone $q)->whereExists($pins)->count();
        $q->select(['id', 'title', 'project_id', 'trashed_at'])->selectSub($this->scope->table('ai_conversation_preferences', $w)->select('pinned')->whereColumn('conversation_id', 'ai_conversations.id')->where('created_by', $user), 'pinned');
        $q->selectSub($this->scope->table('ai_projects', $w)->select('name')->whereColumn('ai_projects.id', 'ai_conversations.project_id'), 'project_name');

        return ['conversations' => array_values($q->orderByRaw('pinned DESC NULLS LAST')->orderByDesc('updated_at')->orderBy('id')->offset(($page - 1) * $perPage)->limit($perPage)->get()->map(fn ($r) => ['id' => (string) $r->id, 'title' => (string) $r->title, 'project_id' => (string) $r->project_id, 'project_name' => (string) $r->project_name, 'pinned' => (bool) $r->pinned, 'trashed_at' => $r->trashed_at === null ? null : (string) $r->trashed_at])->all()), 'scope' => ['workspace_id' => $w, 'project_id' => $project, 'view' => $project === null ? 'all' : 'project', 'trash' => $trash, 'q' => $search, 'page' => $page, 'per_page' => $perPage, 'total' => $total, 'pinned_total' => $pinned, 'last_page' => max(1, (int) ceil($total / $perPage))]];
    }

    /** Management is owner-only; existing authorized project-admin read policy is not a deletion grant.
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function manage(string $w, string $id, array $data): array
    {
        return DB::transaction(function () use ($w, $id, $data) {
            $user = app(TenantContext::class)->userId();
            $c = $this->scope->table('ai_conversations', $w)->where('id', $id)->where('created_by', $user)->where('scoped_execution', false)->lockForUpdate()->firstOrFail();
            abort_if(app(ScopedDrafts::class)->runs($w)->where('conversation_id', $id)->exists(), 404);
            $action = $data['action'];
            if ($action === 'pin') {
                $q = $this->scope->table('ai_conversation_preferences', $w)->where('conversation_id', $id)->where('created_by', $user);
                $p = $q->first();
                if ($p) {
                    $q->update(['pinned' => $data['pinned'], 'updated_at' => now()]);
                } else {
                    $this->scope->insert('ai_conversation_preferences', $w, ['project_id' => $c->project_id, 'conversation_id' => $id, 'created_by' => $user, 'pinned' => $data['pinned']]);
                }
            } elseif ($action === 'rename') {
                $title = trim($data['title']);
                Validator::make(['title' => $title], ['title' => ['required', 'string', 'max:100', 'not_regex:/[\\x00-\\x1f\\x7f]/u']])->validate();
                $this->scope->table('ai_conversations', $w)->where('id', $id)->update(['title' => $title, 'title_customized' => true, 'updated_at' => now()]);
            } elseif ($action === 'trash') {
                // Epoch permanently cancels older accepted work even if restore happens before a worker observes trash.
                if (! $c->trashed_at) {
                    $this->scope->table('ai_conversations', $w)->where('id', $id)->update(['trashed_at' => now(), 'run_epoch' => $c->run_epoch + 1, 'updated_at' => now()]);
                }
            } elseif ($action === 'restore') {
                $this->scope->table('ai_conversations', $w)->where('id', $id)->update(['trashed_at' => null, 'updated_at' => now()]);
            } else {
                abort(422, 'conversation_action_invalid');
            }

            return ['saved' => true, 'conversation' => $id, 'project_id' => $c->project_id, 'action' => $action];
        });
    }
}
