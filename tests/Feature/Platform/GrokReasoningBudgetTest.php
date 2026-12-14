<?php

namespace Tests\Feature\Platform;

use App\Platform\AI\ContextBudget;
use App\Platform\AI\GrokReferenceBudget;
use App\Platform\AI\ReasoningReserve;
use App\Platform\AI\Reservations;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Synthetic usage/prices only. No xAI key, network call, production data or accounting mutation. */
class GrokReasoningBudgetTest extends TestCase
{
    private function rates(): array
    {
        return ['version' => 'synthetic-rates-1', 'model' => 'grok-4.7', 'currency' => 'USD', 'input_usd_per_million' => '2.00', 'output_usd_per_million' => '6.00', 'long_input_usd_per_million' => '4.00', 'long_output_usd_per_million' => '12.00'];
    }

    private function receipt(string $id = 'synthetic-1', array $change = []): array
    {
        return ['id' => $id, 'outcome_known' => true, 'usage' => ['_reported_model' => 'grok-4.7', 'input_tokens' => 1000, 'output_tokens' => 300, 'total_tokens' => 1300, 'input_tokens_details' => ['cached_tokens' => 900], 'output_tokens_details' => ['reasoning_tokens' => 200], ...$change]];
    }

    private function assess(array $receipts, string $reference = '1.25', int $tokens = 650000): array
    {
        Http::preventStrayRequests();
        $r = app(GrokReferenceBudget::class)->assess($receipts, $reference, $tokens, 4000, 2048, 8192, $this->rates());
        Http::assertNothingSent();

        return $r;
    }

    public function test_internal_estimate_is_opt_in_exact_model_separate_and_not_an_upstream_cap(): void
    {
        config(['ai.xai_reasoning_reserve_tokens' => 8192]);
        $this->assertSame(8192, ReasoningReserve::configured('xai', 'grok-4.7'));
        $this->assertSame(0, ReasoningReserve::configured('xai', 'grok-4.6'));
        $this->assertSame(0, ReasoningReserve::configured('gemini', 'gemini-3.8-flash'));
        $m = ['id' => 'grok-4.7', 'context_tokens' => 16000, 'max_output_tokens' => 2048];
        $p = Reservations::plan($m, 'xai', false);
        $this->assertSame(26240, $p['per_attempt_units']);
        $this->assertSame(8192, $p['internal_reasoning_reserve_total']);
        $this->assertSame(Reservations::REASONING_ESTIMATE, $p['policy']);
        $this->assertFalse($p['provider_enforced_reasoning_cap']);
        $this->assertTrue($p['individual_request_may_exceed_estimate']);
        $this->assertTrue(Reservations::perAttempt($p['policy']));
        $this->assertFalse(Reservations::requiresCount($p['policy']));
        $this->assertSame(52480, Reservations::plan($m, 'xai', true)['per_attempt_units']);
        config(['ai.xai_reasoning_reserve_tokens' => 0]);
        $this->assertSame(Reservations::POLICY, Reservations::plan($m, 'xai', false)['policy']);
    }

    public function test_invalid_reasoning_configuration_is_rejected_without_clamping(): void
    {
        config(['ai.xai_reasoning_reserve_tokens' => -1]);
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('reasoning_reserve_configuration_invalid');
        ReasoningReserve::configured('xai', 'grok-4.7');
    }

    public function test_visible_context_is_not_misrepresented_as_a_reasoning_ceiling(): void
    {
        config(['ai.xai_reasoning_reserve_tokens' => 500000]);
        $r = app(ContextBudget::class)->measure(['provider' => 'xai', 'instructions' => 'Synthetic', 'messages' => [], 'web_search' => false, 'allowed_tools' => []], ['id' => 'grok-4.7', 'context_tokens' => 16000, 'max_output_tokens' => 2048]);
        $this->assertTrue($r['fits']);
        $this->assertFalse($r['reasoning_reservation_included_in_output']);
        $this->assertFalse($r['provider_enforced_reasoning_cap_verified']);
        $this->assertTrue($r['internal_reasoning_estimate_is_separate_from_context_capacity']);
    }

    public function test_reported_reasoning_and_cache_subsets_are_not_added_twice_and_duplicates_are_ignored(): void
    {
        $r = $this->assess([$this->receipt(), $this->receipt()]);
        $this->assertTrue($r['may_dispatch_next']);
        $this->assertSame(1300, $r['known_reported_tokens']);
        $this->assertSame('3800000', $r['estimated_spend_nanos_from_reported_units']);
        $this->assertSame(300, $r['observed_receipts'][0]['output_tokens_including_reasoning']);
        $this->assertSame(200, $r['observed_receipts'][0]['reasoning_subset']);
        $this->assertSame(900, $r['observed_receipts'][0]['cached_input_subset']);
        $this->assertFalse($r['accounting_records_modified']);
        $this->assertFalse($r['provider_enforced_cap']);
    }

    public function test_conflicting_duplicate_and_uncertain_outcomes_stop_without_assuming_zero_usage(): void
    {
        $r = $this->assess([$this->receipt(), $this->receipt('synthetic-1', ['output_tokens' => 301, 'total_tokens' => 1301])]);
        $this->assertFalse($r['may_dispatch_next']);
        $this->assertContains('conflicting_duplicate_receipt', $r['reasons']);
        $this->assertNull($r['estimated_spend_nanos_from_reported_units']);
        $r = $this->assess([['id' => 'unknown', 'outcome_known' => false, 'usage' => []]]);
        $this->assertFalse($r['may_dispatch_next']);
        $this->assertContains('previous_outcome_uncertain', $r['reasons']);
        $this->assertNull($r['estimated_spend_nanos_from_reported_units']);
    }

    public function test_missing_receipt_identity_cannot_hide_duplicate_or_unknown_work(): void
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('receipt_identity_required');
        $this->assess([$this->receipt('')]);
    }

    public function test_missing_reasoning_usage_stays_unknown_and_blocks_next_call(): void
    {
        $r = $this->assess([$this->receipt('missing', ['output_tokens_details' => []])]);
        $this->assertFalse($r['may_dispatch_next']);
        $this->assertContains('usage_or_model_unverified', $r['reasons']);
        $this->assertNull($r['estimated_spend_nanos_from_reported_units']);
    }

    public function test_internal_reserve_can_be_exceeded_and_is_recorded_before_stopping_next_call(): void
    {
        $r = $this->assess([$this->receipt('overrun', ['output_tokens' => 9200, 'total_tokens' => 10200, 'output_tokens_details' => ['reasoning_tokens' => 9000]])]);
        $this->assertFalse($r['may_dispatch_next']);
        $this->assertContains('internal_reasoning_estimate_exceeded_review_before_next', $r['reasons']);
        $this->assertSame(9000, $r['observed_receipts'][0]['reasoning_subset']);
        $this->assertSame('57200000', $r['estimated_spend_nanos_from_reported_units']);
    }

    public function test_spending_and_usage_references_include_the_next_request_estimate(): void
    {
        $r = $this->assess([$this->receipt('spend', ['output_tokens' => 80000, 'total_tokens' => 81000])], '0.50');
        $this->assertFalse($r['may_dispatch_next']);
        $this->assertContains('reference_spend_insufficient_for_next_estimate', $r['reasons']);
        $r = $this->assess([$this->receipt()], '1.25', 2000);
        $this->assertFalse($r['may_dispatch_next']);
        $this->assertContains('reference_usage_insufficient_for_next_estimate', $r['reasons']);
    }

    public function test_unknown_tools_modalities_and_service_tiers_cannot_be_certified_as_known_cost(): void
    {
        foreach ([['server_side_tool_usage_details' => ['web_search_calls' => 1]], ['input_tokens_details' => ['image_tokens' => 50]], ['_service_tier' => 'unreviewed']] as $change) {
            $r = $this->assess([$this->receipt('unplanned', $change)]);
            $this->assertFalse($r['may_dispatch_next']);
            $this->assertNull($r['estimated_spend_nanos_from_reported_units']);
        }
    }

    public function test_four_generation_envelope_is_enforced_even_with_remaining_reference_budget(): void
    {
        $r = $this->assess(array_map(fn ($n) => $this->receipt('unique-'.$n), range(1, 4)));
        $this->assertFalse($r['may_dispatch_next']);
        $this->assertContains('maximum_generation_envelope_consumed', $r['reasons']);
        $this->assertSame('15200000', $r['known_token_cost_nanos']);
    }

    public function test_long_context_uses_the_explicit_high_tier_rates(): void
    {
        $r = $this->assess([$this->receipt('long', ['input_tokens' => 200000, 'total_tokens' => 200300])], '2.00');
        $this->assertSame('803600000', $r['estimated_spend_nanos_from_reported_units']);
    }
}
