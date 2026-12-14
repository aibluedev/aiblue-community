<?php

namespace Tests\Unit;

use App\Platform\AI\AssistantConfiguration;
use PHPUnit\Framework\TestCase;

final class AcceptanceDirectiveTest extends TestCase
{
    public function test_targeted_removal_preserves_the_legitimate_remainder(): void
    {
        $remainder = "Keep approved document sources.\nUse Portuguese when requested.";
        $this->assertSame($remainder, AssistantConfiguration::withoutAcceptanceDirective(AssistantConfiguration::SYNTHETIC_ACCEPTANCE_DIRECTIVE.$remainder));
        $this->assertSame('Explain uncertainty briefly; use the configured response language.', AssistantConfiguration::withoutAcceptanceDirective(AssistantConfiguration::SYNTHETIC_ACCEPTANCE_GOAL));
    }

    public function test_user_authored_mentions_are_not_removed_or_render_filtered(): void
    {
        $legitimate = 'Explain the literal test strings ACK-COGNITIVE and PROFILE-CHECK when I ask about their history.';
        $this->assertSame($legitimate, AssistantConfiguration::withoutAcceptanceDirective($legitimate));
    }
}
