<?php

namespace Tests\Feature\Settings;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Platform\Updates\HostUpdates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class UpdatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_ordinary_users_and_operators_without_mfa_cannot_check_or_apply(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get(route('updates.index'))->assertForbidden();
        $this->post(route('updates.check'))->assertForbidden();
        $this->post(route('updates.change', ['action' => 'apply']))->assertForbidden();

        $this->actingAs(User::factory()->create(['is_operator' => true]));
        $this->get(route('updates.index'))->assertRedirect('/settings/security');
        $this->post(route('updates.check'))->assertRedirect('/settings/security');
        $this->post(route('updates.change', ['action' => 'apply']))->assertRedirect('/settings/security');
    }

    public function test_unconfigured_and_unavailable_are_distinct_and_do_not_offer_an_update(): void
    {
        $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]));
        config(['platform_updates.socket' => null, 'platform_updates.key_file' => null]);
        $headers = [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()) ?? '',
        ];
        $this->get(route('updates.index'), $headers)->assertOk()
            ->assertJsonPath('component', 'settings/updates')->assertJsonPath('props.updateIssue', 'not_configured')
            ->assertJsonPath('props.updateStatus', null);
        $this->from(route('updates.index'))->post(route('updates.check'))->assertSessionHasErrors('check');

        $key = tempnam(sys_get_temp_dir(), 'updates-test-');
        $this->assertIsString($key);
        try {
            config(['platform_updates.socket' => $key.'.sock', 'platform_updates.key_file' => $key]);
            $this->get(route('updates.index'), $headers)->assertOk()
                ->assertJsonPath('props.updateIssue', 'bridge_key')->assertJsonPath('props.updateStatus', null);
            file_put_contents($key, str_repeat('a', 64));
            $this->get(route('updates.index'), $headers)->assertOk()
                ->assertJsonPath('props.updateIssue', 'unavailable')->assertJsonPath('props.updateStatus', null);
            $this->post(route('updates.change', ['action' => 'apply']), [
                'release' => str_repeat('b', 64), 'confirmed' => true,
            ])->assertRedirect(route('password.confirm'));
            $this->withSession(['auth.password_confirmed_at' => time()])
                ->from(route('updates.index'))
                ->post(route('updates.change', ['action' => 'apply']), [
                    'release' => str_repeat('b', 64), 'confirmed' => true,
                ])->assertSessionHasErrors('release');
        } finally {
            unlink($key);
        }
    }

    public function test_stale_inertia_assets_request_a_reload_of_updates(): void
    {
        $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]));
        config(['app.asset_url' => 'https://assets.example.test', 'platform_updates.socket' => null, 'platform_updates.key_file' => null]);
        $url = route('updates.index');
        $this->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => 'stale-assets'])
            ->assertConflict()
            ->assertHeader('X-Inertia-Location', $url)
            ->assertHeader('X-Inertia-Version', hash('xxh128', 'https://assets.example.test'))
            ->assertHeaderMissing('Location');
    }

    public function test_recovery_enrollment_preserves_operator_mfa_and_recent_password_guards(): void
    {
        $path = route('updates.change', ['action' => 'request-recovery']);
        $body = ['release' => str_repeat('a', 64), 'operation' => str_repeat('b', 32), 'confirmed' => true];
        $this->actingAs(User::factory()->create(['two_factor_confirmed_at' => now()]));
        $this->post($path, $body)->assertForbidden();
        $this->actingAs(User::factory()->create(['is_operator' => true]));
        $this->post($path, $body)->assertRedirect('/settings/security');
        $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]));
        $this->post($path, $body)->assertRedirect(route('password.confirm'));
    }

    public function test_recovery_enrollment_requires_confirmation_and_an_exact_operation_identifier(): void
    {
        $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]))
            ->withSession(['auth.password_confirmed_at' => time()]);
        $path = route('updates.change', ['action' => 'request-recovery']);
        $this->from(route('updates.index'))->post($path, [
            'release' => str_repeat('a', 64), 'operation' => str_repeat('b', 32),
        ])->assertSessionHasErrors('confirmed');
        $this->from(route('updates.index'))->post($path, [
            'release' => str_repeat('a', 64), 'operation' => '../other-installation', 'confirmed' => true,
        ])->assertSessionHasErrors('operation');
    }

    public function test_recovery_enrollment_uses_verified_session_actor_and_the_existing_hmac_bridge(): void
    {
        $user = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $frame = $this->withRecoveryBridge(['accepted' => true, 'recovery' => [
            'state' => 'authorized', 'execution' => 'not_started', 'expires_at' => time() + 120,
        ]], function (): void {
            $this->post(route('updates.change', ['action' => 'request-recovery']), [
                'release' => str_repeat('a', 64), 'operation' => str_repeat('b', 32), 'confirmed' => true,
                'actor' => 999999, 'tenant' => 'untrusted-caller-scope',
            ])->assertRedirect(route('updates.index'))->assertSessionHasNoErrors();
        });
        $this->assertSame($user->id, $frame['actor']);
        $this->assertSame('request-recovery', $frame['action']);
        $this->assertSame(str_repeat('b', 32), $frame['operation']);
        $this->assertSame(str_repeat('a', 64), $frame['release']);
        $this->assertArrayNotHasKey('tenant', $frame);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $frame['nonce']);
    }

    public function test_enrollment_does_not_accept_an_execution_started_response_as_authorization_only(): void
    {
        $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]))
            ->withSession(['auth.password_confirmed_at' => time()]);
        $this->withRecoveryBridge(['accepted' => true, 'recovery' => [
            'state' => 'authorized', 'execution' => 'started',
        ]], function (): void {
            $this->from(route('updates.index'))->post(route('updates.change', ['action' => 'request-recovery']), [
                'release' => str_repeat('a', 64), 'operation' => str_repeat('b', 32), 'confirmed' => true,
            ])->assertSessionHasErrors('release');
        });
    }

    public function test_independent_preview_and_freeze_require_operator_mfa_and_recent_password(): void
    {
        foreach (['updates.preview' => ['observation_sha256' => str_repeat('a', 64), 'selection' => [str_repeat('b', 64)]],
            'updates.freeze' => ['preview_sha256' => str_repeat('c', 64), 'confirmed' => true]] as $route => $body) {
            $this->actingAs(User::factory()->create());
            $this->post(route($route), $body)->assertForbidden();
            $this->actingAs(User::factory()->create(['is_operator' => true]));
            $this->post(route($route), $body)->assertRedirect('/settings/security');
            $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]));
            $this->post(route($route), $body)->assertRedirect(route('password.confirm'));
        }
    }

    public function test_independent_selection_and_freeze_confirmation_are_validated(): void
    {
        $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]))
            ->withSession(['auth.password_confirmed_at' => time()]);
        $this->from(route('updates.index'))->post(route('updates.preview'), [
            'observation_sha256' => str_repeat('a', 64), 'selection' => array_fill(0, 33, str_repeat('b', 64)),
        ])->assertSessionHasErrors('selection');
        $this->from(route('updates.index'))->post(route('updates.preview'), [
            'observation_sha256' => str_repeat('a', 64), 'selection' => [str_repeat('b', 64), str_repeat('b', 64)],
        ])->assertSessionHasErrors('selection.1');
        $this->from(route('updates.index'))->post(route('updates.preview'), [
            'observation_sha256' => '../not-an-observation', 'selection' => [str_repeat('b', 64)],
        ])->assertSessionHasErrors('observation_sha256');
        $this->from(route('updates.index'))->post(route('updates.freeze'), [
            'preview_sha256' => str_repeat('c', 64),
        ])->assertSessionHasErrors('confirmed');
    }

    public function test_independent_requests_bind_session_actor_and_queue_ack_is_not_completion(): void
    {
        $user = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $frame = $this->withRecoveryBridge(['accepted' => true], function (): void {
            $this->post(route('updates.preview'), ['observation_sha256' => str_repeat('a', 64), 'selection' => [str_repeat('b', 64)],
                'actor' => 999999, 'tenant' => 'not-forwarded', 'plan' => ['private_path' => '/not-forwarded'],
            ])->assertRedirect(route('updates.index'))->assertSessionHasNoErrors()->assertSessionMissing('success');
        });
        $this->assertSame(['action', 'actor', 'release', 'time', 'nonce', 'observation_sha256', 'selection'], array_keys($frame));
        $this->assertSame($user->id, $frame['actor']);
        $this->assertNull($frame['release']);
        $this->assertSame('preview-update', $frame['action']);
        $this->assertSame(str_repeat('a', 64), $frame['observation_sha256']);
        $this->assertSame([str_repeat('b', 64)], $frame['selection']);
        $frame = $this->withRecoveryBridge(['accepted' => true], function (): void {
            $this->post(route('updates.freeze'), ['preview_sha256' => str_repeat('c', 64), 'confirmed' => true,
                'actor' => 999999, 'plan' => ['untrusted' => true],
            ])->assertRedirect(route('updates.index'))->assertSessionHasNoErrors()->assertSessionMissing('success');
        });
        $this->assertSame(['action', 'actor', 'release', 'time', 'nonce', 'preview_sha256'], array_keys($frame));
        $this->assertSame($user->id, $frame['actor']);
        $this->assertSame('freeze-preview', $frame['action']);
        $this->assertSame(str_repeat('c', 64), $frame['preview_sha256']);
        $status = ['installed' => str_repeat('a', 40), 'edition' => 'community', 'platform' => 'linux/amd64',
            'independent' => ['schema' => 'aiblue.updates.public.v1', 'state' => 'unavailable', 'reason' => 'operation_in_progress',
                'observation' => null, 'releases' => [], 'preview' => null, 'history' => [],
                'capabilities' => ['preview' => false, 'freeze' => false, 'apply' => false, 'bulk_apply' => false]]];
        $this->withRecoveryBridge($status, function (): void {
            $this->get(route('updates.index'), ['X-Inertia' => 'true',
                'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()) ?? '',
            ])->assertOk()->assertJsonPath('props.updateStatus.independent.reason', 'operation_in_progress')
                ->assertJsonPath('props.updateStatus.independent.preview', null);
        });
    }

    public function test_independent_bridge_bounds_frames_and_requires_complete_newline_reply(): void
    {
        $base = json_encode(['accepted' => true, 'padding' => ''], JSON_THROW_ON_ERROR);
        $boundary = json_encode(['accepted' => true, 'padding' => str_repeat('x', 262144 - strlen($base) - 1)], JSON_THROW_ON_ERROR)."\n";
        $this->assertSame(262144, strlen($boundary));
        $frame = $this->withRecoveryBridge([], function (): void {
            $result = app(HostUpdates::class)->preview(7, str_repeat('a', 64), array_fill(0, 32, str_repeat('b', 64)));
            $this->assertTrue($result['accepted'] ?? false);
        }, $boundary);
        $this->assertLessThanOrEqual(4096, strlen(json_encode($frame, JSON_THROW_ON_ERROR)) + 66);
        foreach (['{"accepted":true}', json_encode(['accepted' => true, 'padding' => str_repeat('x', 262144 - strlen($base))], JSON_THROW_ON_ERROR)."\n"] as $invalid) {
            $this->withRecoveryBridge([], function (): void {
                $this->assertNull(app(HostUpdates::class)->freeze(7, str_repeat('c', 64)));
            }, $invalid);
        }
        $this->withRecoveryBridge([], function (): void {
            $this->assertNull(app(HostUpdates::class)->preview(7, str_repeat('a', 64), array_fill(0, 65, str_repeat('b', 64))));
        }, expectFrame: false);
    }

    /** @return array<string, mixed> */
    private function withRecoveryBridge(array $reply, callable $request, ?string $rawReply = null, bool $expectFrame = true): array
    {
        $directory = sys_get_temp_dir().'/updates-recovery-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $socket = $directory.'/agent.sock';
        $key = $directory.'/bridge.key';
        $capture = $directory.'/request.json';
        $replyFile = $directory.'/reply.json';
        file_put_contents($replyFile, $rawReply ?? json_encode($reply, JSON_THROW_ON_ERROR)."\n");
        chmod($replyFile, 0600);
        file_put_contents($key, str_repeat('c', 64));
        chmod($key, 0600);
        $program = <<<'PHP'
        $server=stream_socket_server('unix://'.$argv[1],$errno,$error);
        if(!$server){exit(2);}chmod($argv[1],0600);echo "ready\n";fflush(STDOUT);
        $client=stream_socket_accept($server,10);if(!$client){exit(3);}
        $frame=fgets($client,4096);if($frame===false){fclose($client);fclose($server);exit(0);}
        [$mac,$body]=explode(' ',rtrim($frame,"\n"),2);
        if(!hash_equals(hash_hmac('sha256',$body,trim(file_get_contents($argv[2]))),$mac)){exit(4);}
        file_put_contents($argv[3],$body);chmod($argv[3],0600);
        $reply=file_get_contents($argv[4]);$offset=0;
        while($offset<strlen($reply)){$sent=@fwrite($client,substr($reply,$offset));if(!$sent){break;}$offset+=$sent;}
        fclose($client);fclose($server);
        PHP;
        $process = proc_open([PHP_BINARY, '-r', $program, $socket, $key, $capture, $replyFile],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 5);
            $this->assertSame("ready\n", fgets($pipes[1]));
            config(['platform_updates.socket' => $socket, 'platform_updates.key_file' => $key]);
            $request();
            if (! $expectFrame) {
                $this->assertFileDoesNotExist($capture);

                return [];
            }
            $this->assertFileExists($capture);

            return json_decode(file_get_contents($capture), true, 16, JSON_THROW_ON_ERROR);
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
            foreach ([$socket, $key, $capture, $replyFile] as $path) {
                if (file_exists($path)) {
                    unlink($path);
                }
            }
            rmdir($directory);
        }
    }
}
