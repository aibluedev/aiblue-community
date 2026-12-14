<?php

namespace App\Platform\AI;

/** Reviewed official Responses text capabilities, 2026-10-24. Availability still comes from the owner's account. */
final class OfficialModels
{
    public const IDS = ['gpt-6.1-sol', 'gpt-6-astra', 'gpt-6-sol', 'gpt-6-luna', 'gpt-5.6-sol', 'gpt-5.6-terra', 'gpt-5.6-luna'];

    /** @param list<string> $available
     * @return list<array<string, mixed>>
     */
    public static function available(array $available): array
    {
        return array_values(array_map(fn ($id) => ['id' => $id, 'tools' => true, 'web_search' => true, 'context_tokens' => 16000, 'max_output_tokens' => OutputLimits::DEFAULT_RESPONSE, 'documented_max_output_tokens' => 128000, 'documented_context_tokens' => 1050000, 'documentation' => 'https://developers.openai.com/api/docs/models/'.$id], array_filter(self::IDS, fn ($id) => in_array($id, $available, true))));
    }
}
