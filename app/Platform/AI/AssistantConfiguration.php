<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** A single explicit save activates a validated immutable draft, never edits Core or old runs. */
final class AssistantConfiguration
{
    public const NEUTRAL = 'Help the user with clear, useful answers. Admit uncertainty. Follow the authorized project instructions and available capabilities; never invent completed actions, sources or access.';

    public const LEGACY = 'Help the user with clear, useful answers. Admit uncertainty. This is the Community configuration; no proprietary aiBlue Core package is installed.';

    public static function legacyCandidate(string $text): bool
    {
        return in_array($text, [self::LEGACY, 'Help organize and revise clear writing. This is an original synthetic example, not aiBlue Core or a domain expert.', 'Help compare evidence. Distinguish facts from assumptions. This is an original synthetic example, not aiBlue Core or a domain expert.'], true);
    }

    public const SYNTHETIC_ACCEPTANCE_DIRECTIVE = 'For this synthetic acceptance task, begin each response with ACK-COGNITIVE and finish with PROFILE-CHECK. ';

    public static function withoutAcceptanceDirective(string $goal): string
    {
        return str_starts_with($goal, self::SYNTHETIC_ACCEPTANCE_DIRECTIVE) ? substr($goal, strlen(self::SYNTHETIC_ACCEPTANCE_DIRECTIVE)) : $goal;
    }

    public const SYNTHETIC_ACCEPTANCE_GOAL = 'For this synthetic acceptance task, begin each response with ACK-COGNITIVE and finish with PROFILE-CHECK. Explain uncertainty briefly; use the configured response language.';

    public const FIELDS = ['instructions', 'goal', 'tone', 'language', 'knowledge', 'web_search'];

    public function __construct(private Scope $scope, private InstructionDrafts $drafts) {}

    /** @param array{provider:string,model:string}|null $target
     * @return array<string,mixed> */
    public function activate(string $w, string $project, int $expected, ?array $target): array
    {
        app(ProjectAccess::class)->authorizeManage($w, $project);

        return DB::transaction(function () use ($w, $project, $expected, $target) {
            $p = $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
            $d = $this->drafts->open($w, $project, 'assistant');
            abort_unless($d['lock_version'] === $expected, 409, 'instruction_draft_changed');
            abort_unless($p->published_profile === $d['base_profile_id'] || $p->published_profile === $d['profile_id'], 409, 'assistant_configuration_changed');
            try {
                app(Profiles::class)->publish($w, $project, $d['profile_id'], $target);
            } catch (HttpException $e) {
                if ($e->getStatusCode() !== 422) {
                    throw $e;
                }

                return ['activated' => false, 'draft_saved' => true, 'problem' => $e->getMessage(), 'active_profile_id' => $p->published_profile];
            }
            $brand = Scope::decode($p->brand);
            $brand['title'] = $d['configuration']['name'];
            $this->scope->table('ai_projects', $w)->where('id', $project)->update(['name' => $brand['title'], 'brand' => Scope::json($brand), 'updated_at' => now()]);
            $this->scope->table('ai_instruction_drafts', $w)->where('id', $d['id'])->update(['base_profile_id' => $d['profile_id']]);
            $this->scope->insert('ai_configuration_events', $w, ['project_id' => $project, 'actor_id' => app(TenantContext::class)->userId(), 'action' => 'assistant.activated', 'data' => Scope::json(['profile_id' => $d['profile_id'], 'previous_profile_id' => $p->published_profile, 'core_binding_id' => $p->core_binding_id, 'previous_name' => $p->name, 'name' => $brand['title']])]);

            return ['activated' => true, 'profile_id' => $d['profile_id'], 'draft_saved' => true];
        });
    }
}
