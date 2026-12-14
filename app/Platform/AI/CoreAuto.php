<?php

namespace App\Platform\AI;

use App\Platform\Identity\PlanFoundation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Native, bounded local selection. No model classifier, telemetry dependency or provider request. */
final class CoreAuto
{
    /** @param array<string,mixed> $data */
    public function requestHash(array $data): string
    {
        unset($data['routing_decision'], $data['routing_mode']);

        ksort($data);

        return hash('sha256', Scope::json($data));
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    public function preview(string $w, string $project, array $data, bool $chatPresentation = false): array
    {
        app(PlanFoundation::class)->assertAllowed($w, 'chat');
        app(Knowledge::class)->conversation($w, $project, $data['conversation_id']);
        $access = app(CoreAutoAccess::class)->load($w, $project);
        $scope = app(Scope::class);
        $lastMessage = $scope->table('ai_messages', $w)->where('conversation_id', $data['conversation_id'])->where('role', 'user')->orderByDesc('ordinal')->first();
        abort_if($lastMessage && ! $lastMessage->run_id, 422, 'core_auto_no_permitted_model');
        $last = $lastMessage ? $scope->get('ai_runs', $w, $lastMessage->run_id) : null;
        $complex = mb_strlen($data['input']) > 1200 || ($data['response_format'] ?? null) === 'document' || app(Knowledge::class)->attachments($w, $project, $data['conversation_id'])->isNotEmpty();
        $candidates = $access['policy']['allowed_models'];
        usort($candidates, fn ($a, $b) => [$a[$complex ? 'quality_priority' : 'priority'], $a['provider'], $a['model']] <=> [$b[$complex ? 'quality_priority' : 'priority'], $b['provider'], $b['model']]);
        $selected = null;
        foreach ($candidates as $candidate) {
            // Pilot deliberately retains the history's provider. Cross-provider history consent is not implemented.
            if ($last && $last->provider !== $candidate['provider']) {
                continue;
            }
            $choice = [...$data, 'provider' => $candidate['provider'], 'model' => $candidate['model']];
            try {
                $summary = app(Gateway::class)->routingCandidate($w, $project, $choice, chatPresentation: $chatPresentation);
                $selected = ['provider' => $candidate['provider'], 'model' => $candidate['model'], 'reason' => $complex ? 'context_and_quality_policy' : 'task_and_workspace_policy', 'admission' => $summary];
                break;
            } catch (HttpException $error) {
                if (! in_array($error->getStatusCode(), [403, 422], true)) {
                    throw $error;
                }
            }
        }
        abort_unless($selected !== null, 422, 'core_auto_no_permitted_model');
        $proof = [...array_intersect_key($access, array_flip(['grant_sha256', 'policy_sha256', 'core_binding_id'])), 'schema_version' => 1, 'policy_version' => $access['policy']['version'], 'principal_id' => app(TenantContext::class)->userId(), 'workspace_id' => $w, 'project_id' => $project, 'expires_at' => time() + 300, 'request_sha256' => $this->requestHash($data), ...$selected];

        return [...array_intersect_key($selected, array_flip(['provider', 'model', 'reason'])), 'decision' => Crypt::encryptString(Scope::json($proof)), 'expires_in_seconds' => 300];
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    public function confirm(string $w, string $project, array $data, bool $chatPresentation = false): array
    {
        try {
            $proof = Scope::decode(Crypt::decryptString($data['routing_decision'] ?? ''));
        } catch (\Throwable) {
            abort(422, 'core_auto_decision_invalid');
        }
        abort_unless(($proof['expires_at'] ?? 0) > time() && hash_equals($proof['request_sha256'] ?? '', $this->requestHash($data)), 422, 'core_auto_decision_expired_or_changed');
        $this->assertLive($w, $project, $proof);
        $current = app(Gateway::class)->routingCandidate($w, $project, [...$data, 'provider' => $proof['provider'], 'model' => $proof['model']], chatPresentation: $chatPresentation);
        abort_unless($current === $proof['admission'], 422, 'core_auto_decision_expired_or_changed');

        return $proof;
    }

    /** @param array<string,mixed> $proof */
    public function assertLive(string $w, string $project, array $proof): void
    {
        $access = app(CoreAutoAccess::class)->load($w, $project);
        abort_unless(($proof['workspace_id'] ?? null) === $w && ($proof['project_id'] ?? null) === $project && ($proof['principal_id'] ?? null) === app(TenantContext::class)->userId() && ($proof['grant_sha256'] ?? null) === $access['grant_sha256'] && ($proof['policy_sha256'] ?? null) === $access['policy_sha256'] && ($proof['core_binding_id'] ?? null) === $access['core_binding_id'], 403, 'core_auto_policy_or_rights_changed');
    }
}
