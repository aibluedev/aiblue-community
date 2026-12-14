<?php

namespace App\Platform\AI;

use App\Contracts\ChatSkills;
use Illuminate\Support\Facades\Crypt;

final class ChatSkillRuntime
{
    /** @return array<string,mixed>|null */
    public function resolve(string $workspace, string $project, ?string $version, ?string $authorLocale = null): ?array
    {
        if ($version === null && $authorLocale === null) {
            return null;
        }
        abort_unless(app()->bound(ChatSkills::class), 403, 'chat_skills_unavailable');
        $skills = app(ChatSkills::class);
        if ($authorLocale !== null) {
            $skills->authorizeAuthoring($workspace, $project);
            $language = $authorLocale === 'pt_BR' ? 'Brazilian Portuguese' : 'English';

            return ['mode' => 'author', 'locale' => $authorLocale, 'instructions' => "Draft an editable aiBlue Skill in {$language} from the user's request. Return only JSON with string fields name, description and instructions (Markdown). The draft is advisory; use no tools and do not request secrets."];
        }

        return ['mode' => 'use', ...$skills->resolve($workspace, $project, $version)];
    }

    /** @param array<string,mixed> $snapshot */
    public function assertCurrent(string $workspace, string $project, array $snapshot): void
    {
        $frozen = $snapshot['chat_skill'] ?? null;
        if ($frozen === null) {
            return;
        }
        $current = $this->resolve($workspace, $project, $frozen['id'] ?? null, $frozen['locale'] ?? null);
        abort_unless($current !== null && hash_equals($frozen['digest'], hash('sha256', Scope::json($current))), 403, 'chat_skill_changed');
    }

    /** @param array<string,mixed> $resolved
     * @return array<string,mixed> */
    public function freeze(array $resolved): array
    {
        return [...array_intersect_key($resolved, array_flip(['mode', 'id', 'name', 'number', 'scope', 'locale'])),
            'digest' => hash('sha256', Scope::json($resolved))];
    }

    public function conversationIsPrivate(string $workspace, string $conversation): bool
    {
        $runs = app(Scope::class)->table('ai_runs', $workspace)->where('conversation_id', $conversation)->select(['id', 'snapshot'])->cursor();
        foreach ($runs as $run) {
            $snapshot = Scope::decode(Crypt::decryptString($run->snapshot));
            $context = $snapshot['chat_skill'] ?? null;
            if (isset($snapshot['chat_crm']) || ($context !== null && ($context['scope'] ?? 'personal') === 'personal')) {
                return true;
            }
        }

        return false;
    }
}
