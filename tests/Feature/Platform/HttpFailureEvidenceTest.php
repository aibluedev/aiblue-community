<?php

namespace Tests\Feature\Platform;

use App\Infrastructure\Logging\HttpFailureEvidence;
use App\Infrastructure\Logging\SafeLog;
use Illuminate\Http\Request;
use Illuminate\Log\Logger;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Logger as Monolog;
use RuntimeException;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Tests\TestCase;

class HttpFailureEvidenceTest extends TestCase
{
    public function test_fatal_resource_metadata_classifies_engine_limits_without_private_messages(): void
    {
        $error = new FatalError('Allowed memory size of 167772160 bytes exhausted (tried to allocate 33554432 bytes) PRIVATE BOOK', 0, ['type' => E_ERROR, 'file' => '/private/Scope.php', 'line' => 43]);
        $e = HttpFailureEvidence::capture($error, Request::create('/private-document', 'POST'))->metadata;
        $this->assertSame('memory_exhausted', $e['resource_failure']);
        $this->assertSame(167772160, $e['memory_limit_bytes']);
        $this->assertSame(33554432, $e['allocation_bytes']);
        $this->assertStringNotContainsString('PRIVATE', json_encode($e));
        $unknown = HttpFailureEvidence::capture(new RuntimeException('Allowed memory size of 1 bytes exhausted (tried to allocate 2 bytes) PRIVATE'), Request::create('/'))->metadata;
        $this->assertNull($unknown['resource_failure']);
        $this->assertNull($unknown['memory_limit_bytes']);
    }

    public function test_http_failure_has_a_safe_reference_and_does_not_expose_private_exception_content(): void
    {
        \Illuminate\Support\Facades\Route::post('/__synthetic/http-failure', function () {
            throw new RuntimeException('PRIVATE RESPONSE AND CORE');
        });
        $response = $this->postJson('/__synthetic/http-failure', [])->assertStatus(500)->assertJsonPath('message', 'request_failed')->assertDontSee('PRIVATE');
        $this->assertTrue(Str::isUuid($response->json('request_id')));
    }

    public function test_http_diagnostics_keep_only_typed_metadata_without_private_request_or_exception_text(): void
    {
        $request = Request::create('/private-content?secret=DO-NOT-LOG', 'POST', ['prompt' => 'PRIVATE PROMPT']);
        $request->headers->set('Idempotency-Key', 'synthetic-private-key');
        $request->setRouteResolver(fn () => new Route('POST', 'projects/{project}/runs', fn () => null));
        $evidence = HttpFailureEvidence::capture(new RuntimeException('PRIVATE CORE and document content'), $request);
        $handler = new TestHandler;
        $logger = new Logger(new Monolog('test', [$handler]));
        (new SafeLog)($logger);
        $logger->error('PRIVATE RESPONSE', ['safe_http_failure' => $evidence, 'secret' => 'DO-NOT-LOG']);
        $record = $handler->getRecords()[0];
        $encoded = json_encode([$record->message, $record->context, $record->extra], JSON_THROW_ON_ERROR);
        foreach (['PRIVATE', 'DO-NOT-LOG', 'synthetic-private-key', 'private-content'] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }
        $this->assertSame('projects/{project}/runs', $record->context['safe_http_failure']['route']);
        $this->assertSame(hash('sha256', 'synthetic-private-key'), $record->context['safe_http_failure']['idempotency_sha256']);
        $this->assertSame($request->attributes->get('safe_failure_id'), $record->context['safe_http_failure']['id']);
        $logger->error('secret', ['safe_http_failure' => ['prompt' => 'PRIVATE']]);
        $this->assertSame([], $handler->getRecords()[1]->context);
    }
}
