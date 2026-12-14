<?php

// Public assembly unit acceptance only. Collaborators are synthetic, without private Core, DB or provider.
use App\Platform\AI\AdmitRun;
use App\Platform\AI\ChatPresentationPolicy;
use App\Platform\AI\CoreAuto;
use App\Platform\AI\Credentials;
use App\Platform\AI\Fixture;
use App\Platform\AI\Gateway;
use App\Platform\AI\Knowledge;
use App\Platform\AI\Profiles;
use App\Platform\AI\Scope;
use Symfony\Component\HttpKernel\Exception\HttpException;

$root = dirname(__DIR__, 2);
require $root.'/tests/Fixtures/chat-presentation-public-doubles.php';
require $root.'/vendor/autoload.php';
foreach (['ContextLimits', 'ContextBudget', 'ChatPresentationPolicy', 'Gateway', 'CoreAuto', 'AdmitRun'] as $name) {
    require $root.'/app/Platform/AI/'.$name.'.php';
}
Fixture::$gateway = new Gateway(new Scope, new Profiles, new Credentials, new Knowledge);
$data = ['conversation_id' => 'conversation', 'input' => 'Original user message', 'provider' => 'openai', 'model' => 'fixture-model', 'web_search' => false];
function same($actual, $expected, string $label = ''): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($label.' mismatch');
    }
}
function expectHttp(callable $fn, int $status, string $code): void
{
    try {
        $fn();
    } catch (HttpException $error) {
        same($error->getStatusCode(), $status);
        same($error->getMessage(), $code);

        return;
    }
    throw new RuntimeException('Expected bounded rejection');
}
$count = 0;
function check(string $name, callable $fn): void
{
    global $count;
    Fixture::reset();
    $fn();
    $count++;
    echo 'ok '.$count.' - '.$name.PHP_EOL;
}
echo "TAP version 13\n";
check('policy keeps original prefix and freezes literal bounded overhead', function () {
    $prefix = "Original workspace\nOriginal public instructions — café";
    $policy = (new ChatPresentationPolicy)->append($prefix);
    same(substr($policy['instructions'], 0, strlen($prefix)), $prefix);
    $suffix = substr($policy['instructions'], strlen($prefix));
    same(substr($suffix, 0, 2), "\n\n");
    $guidance = substr($suffix, 2);
    $m = $policy['manifest'];
    same($m['guidance_sha256'], hash('sha256', $guidance));
    same($m['guidance_utf8_bytes'], strlen($guidance));
    same($m['guidance_characters'], mb_strlen($guidance));
    same($m['appended_utf8_bytes'], strlen($suffix));
    same($m['appended_characters'], mb_strlen($suffix));
    if (strlen($guidance) > 2048) {
        throw new RuntimeException('Guidance not short');
    }
    same($m['schema_sha256'], hash_file('sha256', dirname(__DIR__, 2).'/resources/js/lib/rich-response/rich-block.schema.json'));
    foreach (['semantic', 'progress', 'point_semantics', 'cell_semantics', 'fixed categorical', 'No extra model/tool call'] as $literal) {
        if (! str_contains($guidance, $literal)) {
            throw new RuntimeException('Missing presentation contract');
        }
    }
});
check('actual routingCandidate is opt-in; fake request fields cannot enable presentation', function () use ($data) {
    $plain = Fixture::$gateway->routingCandidate('workspace', 'project', $data);
    $baseline = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/chat-presentation-baseline.json'), true, 512, JSON_THROW_ON_ERROR);
    same($plain, $baseline[array_key_exists('native_search_max_calls', Fixture::$captured[0]) ? 'default_routing_summary' : 'full_default_routing_summary']);
    same(array_key_exists('chat_presentation', $plain), false);
    $measured = Fixture::$captured[0];
    $fake = Fixture::$gateway->routingCandidate('workspace', 'project', [...$data, 'chatPresentation' => true, 'chat_presentation' => true]);
    same($plain, $fake);
    same(Fixture::$captured[1], $measured);
    $rich = Fixture::$gateway->routingCandidate('workspace', 'project', $data, chatPresentation: true);
    $last = Fixture::$captured[2];
    $manifest = $rich['chat_presentation'];
    same($last['instructions'], (new ChatPresentationPolicy)->append($measured['instructions'])['instructions']);
    $last['instructions'] = $measured['instructions'];
    same($last, $measured);
    foreach (['configuration_version', 'profile_digest', 'pricing_sha256', 'requires_provider_count'] as $k) {
        same($rich[$k], $plain[$k], $k);
    }
    if ($rich['estimated_admission_units'] <= $plain['estimated_admission_units']) {
        throw new RuntimeException('Guidance must remain measured additional input');
    }
    same($rich['estimated_admission_units'] - $plain['estimated_admission_units'], strlen(Scope::json(Fixture::$captured[2])) - strlen(Scope::json(Fixture::$captured[0])));
    same(Fixture::$order, ['measure', 'measure', 'measure']);
});
check('actual AdmitRun submission freezes measured guide, digest and unchanged user input', function () use ($data) {
    $run = (new AdmitRun)->submit('workspace', 'project', $data, 'synthetic-key', chatPresentation: true)['run'];
    $json = base64_decode($run->snapshot, true);
    $snapshot = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    same($run->snapshot_digest, hash('sha256', $json));
    same($snapshot['request']['instructions'], Fixture::$captured[0]['instructions']);
    same($snapshot['effective_instruction_sha256'], hash('sha256', $snapshot['request']['instructions']));
    same($snapshot['runtime_manifest']['effective_sha256'], $snapshot['effective_instruction_sha256']);
    same($snapshot['chat_presentation']['revision'], ChatPresentationPolicy::REVISION);
    same($snapshot['limits']['context_budget']['components']['chat_presentation_guidance_bytes'], $snapshot['chat_presentation']['appended_utf8_bytes']);
    same($snapshot['limits']['context_bytes'], strlen(Scope::json(Fixture::$captured[0])));
    same(Fixture::$order, ['measure', 'reserve']);
    same(Fixture::$rows['ai_messages']['ai_messages-1']['content'], $data['input']);
    same($snapshot['request']['messages'], [['role' => 'user', 'content' => $data['input']]]);
    same($run->request_hash, hash('sha256', Scope::json(['project', $data])));
    same($run->state, 'queued');
    same($snapshot['funding_mode'], 'provider_direct');
});
check('actual historical replay returns original snapshot before assembly or reservation', function () use ($data) {
    $existing = (object) ['request_hash' => hash('sha256', Scope::json(['project', $data])), 'snapshot' => 'retained-original-ciphertext', 'snapshot_digest' => 'retained-original-digest'];
    Fixture::$existing = $existing;
    $actual = Fixture::$gateway->submit('workspace', 'project', $data, 'retained-key', chatPresentation: true);
    same($actual, $existing);
    same(Fixture::$captured, []);
    same(Fixture::$order, []);
    same(Fixture::$rows, []);
    expectHttp(fn () => Fixture::$gateway->submit('workspace', 'project', [...$data, 'input' => 'changed'], 'retained-key', chatPresentation: true), 409, 'idempotency_conflict');
    same(Fixture::$order, []);
});
check('actual CoreAuto preview and confirmation have identical presentation admission', function () use ($data) {
    $auto = new CoreAuto;
    $preview = $auto->preview('workspace', 'project', $data, chatPresentation: true);
    $confirm = [...$data, 'routing_mode' => 'core_auto', 'routing_decision' => $preview['decision']];
    $baseline = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/chat-presentation-baseline.json'), true, 512, JSON_THROW_ON_ERROR);
    same($auto->requestHash($data), $baseline['request_hashes'][0]);
    same($auto->requestHash($confirm), $baseline['request_hashes'][1]);
    same($auto->requestHash([...$data, 'input' => 'modified']), $baseline['request_hashes'][2]);
    $proof = $auto->confirm('workspace', 'project', $confirm, chatPresentation: true);
    same($proof['admission']['chat_presentation']['revision'], ChatPresentationPolicy::REVISION);
    same(Fixture::$captured[0], Fixture::$captured[1]);
    expectHttp(fn () => $auto->confirm('workspace', 'project', $confirm), 422, 'core_auto_decision_expired_or_changed');
    expectHttp(fn () => $auto->confirm('other-workspace', 'project', $confirm, chatPresentation: true), 403, 'core_auto_policy_or_rights_changed');
    expectHttp(fn () => $auto->confirm('workspace', 'project', [...$confirm, 'input' => 'changed'], chatPresentation: true), 422, 'core_auto_decision_expired_or_changed');
    same(Fixture::$rows, []);
});
check('specialized authoring keeps its existing instructions and internal auto-step rejects opt-in', function () use ($data) {
    Fixture::$authoring = true;
    $plain = Fixture::$gateway->routingCandidate('workspace', 'project', $data);
    $enabled = Fixture::$gateway->routingCandidate('workspace', 'project', $data, chatPresentation: true);
    same($plain, $enabled);
    same(Fixture::$captured[0], Fixture::$captured[1]);
    same(array_key_exists('chat_presentation', $enabled), false);
    expectHttp(fn () => Fixture::$gateway->submit('workspace', 'project', $data, 'test-key', autoStep: ['kind' => 'extraction'], chatPresentation: true), 422, 'chat_presentation_scope_invalid');
});
check('real HTTP entry opts in internally while provider/replay source stays unchanged', function () use ($root) {
    $http = file_get_contents($root.'/app/Http/Controllers/AI/RunController.php');
    same(substr_count($http, 'chatPresentation: true'), 2);
    // The input validator has no opt-in field; existing SSE replay does not assemble a new request.
    $validation = substr($http, 0, strpos($http, 'if ($r->route()->getName()'));
    same(str_contains($validation, "'chat_presentation'"), false);
    same(str_contains($validation, "'chatPresentation'"), false);
    $events = substr($http, strpos($http, 'public function events('));
    same(str_contains($events, 'ChatPresentationPolicy'), false);
    same(str_contains($events, 'chatPresentation'), false);
});
echo '1..'.$count.PHP_EOL;
