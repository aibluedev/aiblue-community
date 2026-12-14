<?php

namespace Tests\Unit\Credits;

use App\Platform\Credits\Decimal;
use App\Platform\Credits\Pricing;
use App\Platform\Credits\UsageNormalizer;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class UsagePricingTest extends TestCase
{
    /** @return array<string,mixed> */
    private function frozen(array $prices = [], array $policy = []): array
    {
        return ['provider' => 'openai', 'rate' => ['input_ceiling' => 2000000, 'service_tier' => 'standard', 'response_models' => ['exact-model'], 'prices' => ['input' => '1000000000', 'cached_input' => '500000000', 'cache_write_5m' => '1250000000', 'cache_write_1h' => '2000000000', 'cache_write_unknown' => null, 'output' => '10000000000', 'web_search_call' => '1000000000', ...$prices]], 'policy' => ['currency' => 'USD', 'markup_bps' => 30000, 'kind' => 'licensed_hosted', 'credit_value_nanos' => '10000000', 'rounding' => 'ceil', 'excluded_costs' => [], ...$policy]];
    }

    private function n(string $provider, array $usage, array $context = []): array
    {
        return (new UsageNormalizer)->normalize($provider, UsageNormalizer::api($provider), 'exact-model', $usage, $context);
    }

    public function test_openai_reasoning_and_cache_are_subsets_not_additional_tokens(): void
    {
        $n = $this->n('openai', ['input_tokens' => 100, 'output_tokens' => 30, 'total_tokens' => 130, 'input_tokens_details' => ['cached_tokens' => 40], 'output_tokens_details' => ['reasoning_tokens' => 20]]);
        $q = (new Pricing)->quote($n, $this->frozen());
        $this->assertSame(60, $n['components']['input']);
        $this->assertSame(40, $n['components']['cached_input']);
        $this->assertSame(30, $n['components']['output']);
        $this->assertSame(20, $n['reasoning_tokens']);
        $this->assertSame('380000', $q['cost_nanos']);
        $this->assertSame('1520000', $q['sale_nanos']);
        $this->assertSame(1, $q['credits']);
    }

    public function test_claude_input_excludes_cache_and_creation_ttl_breakdown_is_disjoint(): void
    {
        $n = $this->n('anthropic', ['provider_usage' => ['input_tokens' => 10, 'output_tokens' => 30, 'cache_read_input_tokens' => 50, 'cache_creation_input_tokens' => 20, 'cache_creation' => ['ephemeral_5m_input_tokens' => 15, 'ephemeral_1h_input_tokens' => 5]]]);
        $this->assertSame(80, $n['input_tokens']);
        $this->assertSame(110, $n['total_tokens']);
        $q = (new Pricing)->quote($n, $this->frozen());
        $this->assertSame('363750', $q['cost_nanos']);
        $this->assertNull($n['reasoning_tokens']);
    }

    public function test_partial_cache_ttl_does_not_double_count_or_invent_a_cache_write_price(): void
    {
        $n = $this->n('anthropic', ['input_tokens' => 10, 'output_tokens' => 5, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 20, 'cache_creation' => ['ephemeral_5m_input_tokens' => 15]]);
        $this->assertSame(20, $n['components']['cache_write_unknown']);
        $this->assertSame(0, $n['components']['cache_write_5m']);
        $this->assertSame('unresolved', (new Pricing)->quote($n, $this->frozen())['status']);
    }

    public function test_gemini_thoughts_and_tool_prompt_tokens_are_counted_once(): void
    {
        $n = $this->n('gemini', ['provider_usage' => ['promptTokenCount' => 100, 'toolUsePromptTokenCount' => 10, 'candidatesTokenCount' => 30, 'thoughtsTokenCount' => 20, 'cachedContentTokenCount' => 20, 'totalTokenCount' => 160]]);
        $this->assertSame(110, $n['input_tokens']);
        $this->assertSame(50, $n['output_tokens']);
        $this->assertSame(160, $n['total_tokens']);
        $this->assertSame(90, $n['components']['input']);
        $this->assertSame('600000', (new Pricing)->quote($n, $this->frozen())['cost_nanos']);
    }

    public function test_xai_responses_reasoning_is_in_output_and_native_tools_use_reported_counts(): void
    {
        $n = $this->n('xai', ['input_tokens' => 100, 'output_tokens' => 50, 'total_tokens' => 150, 'input_tokens_details' => ['cached_tokens' => 40], 'output_tokens_details' => ['reasoning_tokens' => 30], 'server_side_tool_usage_details' => ['web_search_calls' => 2]], ['web_search' => true]);
        $this->assertSame(50, $n['components']['output']);
        $this->assertSame(2, $n['tools']['web_search_call']);
        $this->assertSame('2580000', (new Pricing)->quote($n, $this->frozen())['cost_nanos']);
    }

    public function test_search_enabled_does_not_mean_search_executed_and_query_strings_are_not_billable_calls(): void
    {
        $base = ['input_tokens' => 100, 'output_tokens' => 30, 'total_tokens' => 130, 'input_tokens_details' => ['cached_tokens' => 0]];
        $none = $this->n('openai', [...$base, 'web_search_calls' => 0], ['web_search' => true]);
        $this->assertSame(0, $none['tools']['web_search_call']);
        $gemini = $this->n('gemini', ['provider_usage' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 30, 'cachedContentTokenCount' => 0, 'totalTokenCount' => 130], 'search_usage' => ['count' => 4, 'billable_calls' => null]], ['web_search' => true]);
        $this->assertNull($gemini['tools']['web_search_call']);
        $this->assertSame('unresolved', (new Pricing)->quote($gemini, $this->frozen())['status']);
        $this->assertSame('priced', (new Pricing)->quote($gemini, $this->frozen(policy: ['excluded_costs' => ['native_search_fees']]))['status']);
    }

    public function test_unknown_cache_breakdown_is_not_assumed_zero_but_uniform_pricing_is_identifiable(): void
    {
        $n = $this->n('openai', ['input_tokens' => 100, 'output_tokens' => 30, 'total_tokens' => 130]);
        $this->assertNull($n['cached_tokens']);
        $this->assertSame('unresolved', (new Pricing)->quote($n, $this->frozen())['status']);
        $this->assertSame('priced', (new Pricing)->quote($n, $this->frozen(['cached_input' => '1000000000']))['status']);
    }

    public function test_three_hundred_percent_markup_means_one_dollar_cost_four_dollar_sale(): void
    {
        $n = $this->n('openai', ['input_tokens' => 1000000, 'output_tokens' => 0, 'total_tokens' => 1000000, 'input_tokens_details' => ['cached_tokens' => 0]]);
        $q = (new Pricing)->quote($n, $this->frozen());
        $this->assertSame('1000000000', $q['cost_nanos']);
        $this->assertSame('4000000000', $q['sale_nanos']);
        $this->assertSame(400, $q['credits']);
        $this->assertFalse($q['customer_payment_received']);
    }

    public function test_decimal_rounding_is_exact_and_credit_debit_rounds_up(): void
    {
        $this->assertSame('123456789', Decimal::nanos('0.123456789'));
        $this->assertSame('0.123456789', Decimal::money('123456789'));
        $this->assertSame('2', Decimal::round('1.000000001'));
        $this->assertSame('1', Decimal::round('1.499999999', 'half_up'));
        $this->assertSame('2', Decimal::round('1.5', 'half_up'));
        $this->assertSame(2, Decimal::credits('10000001', '10000000'));
    }

    public function test_missing_usage_and_inconsistent_totals_are_unresolved(): void
    {
        foreach ([[], ['input_tokens' => 10, 'output_tokens' => 20, 'total_tokens' => 29], ['input_tokens' => 10, 'output_tokens' => 20, 'total_tokens' => 30, 'input_tokens_details' => ['cached_tokens' => 11]]] as $u) {
            $this->assertSame('unresolved', (new Pricing)->quote($this->n('openai', $u), $this->frozen())['status']);
        }
    }

    public function test_reported_modalities_are_subsets_of_uniform_token_prices(): void
    {
        $n = $this->n('openai', ['input_tokens' => 100, 'output_tokens' => 30, 'total_tokens' => 130, 'input_tokens_details' => ['cached_tokens' => 0, 'image_tokens' => 80, 'audio_tokens' => 10]]);
        $this->assertSame(80, $n['modalities']['input_tokens_details']['image_tokens']);
        $this->assertSame('400000', (new Pricing)->quote($n, $this->frozen())['cost_nanos']);
    }

    public function test_transcription_uses_exact_reported_seconds_not_ceiled_local_duration(): void
    {
        $n = (new UsageNormalizer)->normalize('openai', 'audio-transcriptions/v1', 'gpt-transcribe', ['seconds' => '1.25', 'validated_audio_seconds' => 2]);
        $q = (new Pricing)->quote($n, $this->frozen(['audio_second' => '1000000']));
        $this->assertSame('1250000', $q['cost_nanos']);
        $unknown = (new UsageNormalizer)->normalize('openai', 'audio-transcriptions/v1', 'gpt-transcribe', ['validated_audio_seconds' => 2]);
        $this->assertSame('unresolved', (new Pricing)->quote($unknown, $this->frozen())['status']);
    }

    public function test_licensed_rounding_never_drops_below_four_times_the_unrounded_covered_cost(): void
    {
        $n = $this->n('openai', ['input_tokens' => 1, 'output_tokens' => 0, 'total_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0]]);
        $q = (new Pricing)->quote($n, $this->frozen(['input' => '100001'], ['rounding' => 'half_up']));
        $this->assertSame('1', $q['sale_nanos']);
    }

    public function test_exact_response_model_service_tier_and_context_must_be_covered(): void
    {
        foreach ([['_reported_model' => 'different-model'], ['_service_tier' => 'priority'], ['input_tokens' => 2000001, 'total_tokens' => 2000001]] as $change) {
            $n = $this->n('openai', [...['input_tokens' => 1, 'output_tokens' => 0, 'total_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0]], ...$change]);
            $this->assertSame('unresolved', (new Pricing)->quote($n, $this->frozen())['status']);
        }
    }

    public function test_unbounded_native_search_is_blocked_before_credit_dispatch(): void
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('credit_native_tool_bound_unavailable');
        (new Pricing)->reserve([...$this->frozen(), 'provider' => 'xai'], 1000, 100, false, true, 'responses/v1');
    }

    public function test_native_web_credit_reservation_uses_the_frozen_wire_ceiling_instead_of_the_old_two_call_constant(): void
    {
        $pricing = new Pricing;
        $legacy = $pricing->reserve($this->frozen(), 1000, 100, false, true, 'responses/v1');
        $current = $pricing->reserve([...$this->frozen(), 'native_search_max_calls' => 6], 1000, 100, false, true, 'responses/v1');
        // Native call prices are expressed per thousand calls, independently of token prices.
        $this->assertSame('4000000', bcsub($current['cost_nanos'], $legacy['cost_nanos'], 0));
        $this->assertGreaterThan($legacy['credits'], $current['credits']);
    }
}
