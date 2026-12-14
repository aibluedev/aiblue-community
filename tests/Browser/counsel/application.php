<?php

use App\Infrastructure\AI\GuardedRequest;
use App\Platform\AI\Scope;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Http\Request;
use Symfony\Component\Console\Input\ArgvInput;

$fixturePath = getenv('COUNSEL_BROWSER_FIXTURE');
if (getenv('APP_ENV') !== 'testing' || ! $fixturePath || ! is_readable($fixturePath)) {
    throw new RuntimeException('A disposable Counsel test fixture is required.');
}
$urlPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (PHP_SAPI === 'cli-server' && is_string($urlPath) && preg_match('~\A/build/[A-Za-z0-9_./-]+\z~', $urlPath)
    && ! str_contains($urlPath, '..') && is_file(dirname(__DIR__, 3).'/public'.$urlPath)) {
    return false;
}
$fixture = json_decode(file_get_contents($fixturePath), true, 32, JSON_THROW_ON_ERROR);
require dirname(__DIR__, 3).'/vendor/autoload.php';

/** Offline and fail closed: every HTTP terminal goes through the simulated adapter. */
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->afterBootstrapping(RegisterProviders::class, function ($app) use ($fixture): void {
    if (! str_starts_with((string) config('database.connections.pgsql.host'), '/private/tmp/')
        && ! str_starts_with((string) config('database.connections.pgsql.host'), '/tmp/')) {
        throw new RuntimeException('A disposable local PostgreSQL socket is required.');
    }
    config($fixture['config']);
    $app->register(require base_path('commercial/official-ai-counsel/register.php'));
    $app->instance(GuardedRequest::class, new class($fixture['transport_log']) extends GuardedRequest
    {
        public function __construct(private string $log) {}

        public function terminal(): callable
        {
            return new MockHandler([function ($request): Response {
                $wire = Scope::decode((string) $request->getBody());
                $messages = array_column($wire['input'], 'content');
                $prompt = end($messages);
                $facts = Scope::decode(substr($prompt, strpos($prompt, "\n\n{\"question\"") + 2));
                $id = 'counsel-browser-'.bin2hex(random_bytes(6));
                $response = ['id' => $id, 'model' => $wire['model']];
                $frames = [['type' => 'response.created', 'response' => $response]];
                file_put_contents($this->log, $id.PHP_EOL, FILE_APPEND | LOCK_EX);
                usleep(120000);
                if (isset($facts['participant_ids'])) {
                    $answer = Scope::json(['interpretation' => 'Compare the witness reports', 'criteria' => ['Check provenance'], 'sources' => $facts['source_ids'], 'participants' => $facts['participant_ids'], 'gaps' => []]);
                } elseif (isset($facts['candidate_answers'])) {
                    $refs = array_map(fn ($candidate) => ['id' => $candidate['id'], 'quote' => $candidate['text']], $facts['candidate_answers']);
                    $hasSource = ! empty($facts['sources']);
                    if ($hasSource) {
                        $refs[] = ['id' => 'source-1', 'quote' => 'The register shows 40.'];
                    }
                    $claim = ['text' => $hasSource ? 'The register supports 40.' : 'Compare the proposed routes after confirming capacity.', 'refs' => $refs];
                    $answer = Scope::json(['outcome' => $hasSource ? 'supported' : 'conditional', 'conclusion' => $claim, 'rationale' => [$claim], 'agreements' => [], 'disagreements' => [],
                        'assumptions' => $hasSource ? [] : ['Confirm capacity first.'], 'gaps' => $hasSource ? [] : ['No external verification.'], 'next_steps' => ['Review the record.']]);
                } elseif (str_contains($facts['question'], 'parcial') && $wire['model'] === 'synthetic-counsel-c') {
                    $answer = null;
                } else {
                    $answer = $wire['model'] === 'synthetic-counsel-a' ? 'First witness proposes 40.' : 'Second witness proposes 40.';
                }
                if ($answer !== null) {
                    $frames[] = ['type' => 'response.output_text.delta', 'delta' => $answer];
                    $frames[] = ['type' => 'response.completed', 'response' => [...$response, 'output' => [], 'usage' => ['input_tokens' => 120, 'output_tokens' => 20, 'total_tokens' => 140]]];
                }

                return new Response(200, ['Content-Type' => 'text/event-stream'], implode('', array_map(fn ($frame) => 'data: '.Scope::json($frame)."\n\n", $frames)));
            }]);
        }
    });
});

if (PHP_SAPI === 'cli') {
    exit($app->handleCommand(new ArgvInput));
}
$app->handleRequest(Request::capture());
