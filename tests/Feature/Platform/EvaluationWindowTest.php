<?php

namespace Tests\Feature\Platform;

use App\Jobs\ExecuteAIRun;
use App\Platform\AI\EvaluationWindow;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class EvaluationWindowTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('AIBLUE_ISOLATED_GROK_WINDOW');
        parent::tearDown();
    }

    public function test_new_runs_fit_inside_worker_lease_and_visibility_without_changing_old_snapshots(): void
    {
        config(['queue.default' => 'redis', 'ai.xai_evaluation_transport_seconds' => 180]);
        $worker = (new ExecuteAIRun(1, 'tenant', 'workspace', 'run'))->timeout;
        foreach ([
            ['anthropic', 'claude-opus-5-5'],
            ['openai', 'gpt-6.1-sol'],
            ['gemini', 'gemini-3.8-flash'],
            ['xai', 'grok-4.7'],
        ] as [$provider, $model]) {
            $legacy = EvaluationWindow::restore(null, $provider, $model);
            $this->assertSame(180, $legacy['provider_seconds']);
            $this->assertSame($legacy, EvaluationWindow::restore($legacy, $provider, $model));
            $window = EvaluationWindow::freeze($provider, $model);
            $this->assertSame(900, $window['provider_seconds']);
            $this->assertSame(60, $window['read_seconds']);
            $this->assertSame($window, EvaluationWindow::restore($window, $provider, $model));
            $this->assertTrue(EvaluationWindow::usesQueue($window));
            $this->assertGreaterThan($window['provider_seconds'], $window['run_seconds']);
            $this->assertGreaterThan($window['run_seconds'], $worker);
            $this->assertGreaterThan($worker, $window['lease_seconds']);
            $this->assertGreaterThan($window['lease_seconds'], config('queue.connections.redis.retry_after'));
        }
    }

    public function test_legacy_queue_overrides_keep_work_inside_the_existing_visibility_timeout(): void
    {
        config(['queue.default' => 'redis', 'queue.connections.redis.retry_after' => 360]);
        $this->assertSame(180, EvaluationWindow::freeze('openai', 'gpt-6.1-sol')['provider_seconds']);
    }

    public function test_extended_policy_is_frozen_bounded_and_independent_of_later_configuration(): void
    {
        config(['ai.installation_id' => 'aiblue-core-evaluation-synthetic', 'ai.xai_evaluation_transport_seconds' => 900]);
        putenv('AIBLUE_ISOLATED_GROK_WINDOW=prepared-no-automatic-retry');
        $p = EvaluationWindow::freeze('xai', 'grok-4.7');
        $this->assertSame([1, 900, 900, 930, 990], array_values($p));
        config(['ai.xai_evaluation_transport_seconds' => 180]);
        $this->assertSame($p, EvaluationWindow::restore($p, 'xai', 'grok-4.7'));
        $this->assertFalse(EvaluationWindow::usesQueue($p));
        $this->assertSame(900, EvaluationWindow::freeze('xai', 'grok-4.7')['provider_seconds']);
    }

    public function test_production_or_non_evaluation_installation_cannot_use_extended_transport(): void
    {
        config(['ai.installation_id' => 'aiblue-core-evaluation-synthetic', 'ai.xai_evaluation_transport_seconds' => 900]);
        putenv('AIBLUE_ISOLATED_GROK_WINDOW=prepared-no-automatic-retry');
        $this->app->instance('env', 'production');
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('isolated_evaluation_transport_required');
        EvaluationWindow::freeze('xai', 'grok-4.7');
    }

    public function test_missing_process_guard_fails_instead_of_silently_shortening_the_window(): void
    {
        config(['ai.installation_id' => 'aiblue-core-evaluation-synthetic', 'ai.xai_evaluation_transport_seconds' => 900]);
        putenv('AIBLUE_ISOLATED_GROK_WINDOW');
        $this->expectException(HttpException::class);
        EvaluationWindow::freeze('xai', 'grok-4.7');
    }
}
