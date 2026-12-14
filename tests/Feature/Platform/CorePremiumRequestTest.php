<?php

namespace Tests\Feature\Platform;

use App\Contracts\CommunityCommerceAuthority;
use App\Models\User;
use App\Platform\Commerce\CorePremiumRequests;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CorePremiumRequestTest extends TestCase
{
    use DatabaseMigrations;

    private string $key;

    private array $scope;

    private User $operator;

    private string $local;

    private const INBOX = '/official-store/administration/core-premium-requests';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->key = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->scope = ['installation' => (string) Str::uuid(), 'tenant' => (string) Str::uuid(), 'workspace' => (string) Str::uuid()];
        $this->operator = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        ['tenant' => $tenant, 'workspace' => $workspace] = $this->scope;
        DB::table('tenants')->insert(['id' => $tenant, 'name' => 'Test tenant']);
        DB::table('workspaces')->insert(['id' => $workspace, 'tenant_id' => $tenant, 'name' => 'Test workspace']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $tenant, 'user_id' => $this->operator->id, 'role' => 'admin']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $tenant, 'workspace_id' => $workspace, 'user_id' => $this->operator->id]);
        $this->local = "/tenants/$tenant/workspaces/$workspace/core-rights/request";
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => time()]);
        DB::setDefaultConnection('pgsql');
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function proof(string $action): array
    {
        $time = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $message = CorePremiumRequests::message($action, $this->scope['installation'], $this->scope['tenant'], $this->scope['workspace'], $time, $nonce);

        return ['X-AiBlue-Time' => $time, 'X-AiBlue-Nonce' => $nonce, 'X-AiBlue-Signature' => base64_encode(sodium_crypto_sign_detached($message, $this->key))];
    }

    private function central(string $action)
    {
        return $this->postJson(CorePremiumRequests::PATH, ['action' => $action, ...$this->scope], $this->proof($action));
    }

    public function test_verified_request_is_idempotent_scoped_and_only_central_reviewer_can_decide(): void
    {
        $this->central('status')->assertNotFound();
        $this->mock(CommunityCommerceAuthority::class)->shouldReceive('verifiedDeliveryKey')->with($this->scope['installation'])
            ->andReturn(base64_encode(sodium_crypto_sign_publickey_from_secretkey($this->key)));
        $this->central('status')->assertExactJson(['status' => 'none']);
        $headers = $this->proof('submit');
        $body = ['action' => 'submit', ...$this->scope];
        $this->postJson(CorePremiumRequests::PATH, $body, $headers)->assertExactJson(['status' => 'pending']);
        $this->postJson(CorePremiumRequests::PATH, $body, $headers)->assertForbidden();
        $this->central('submit')->assertExactJson(['status' => 'pending']);
        $this->assertDatabaseCount('central_core_premium_requests', 1);
        $id = DB::table('central_core_premium_requests')->value('id');
        $this->postJson(self::INBOX.'/'.$id, ['status' => 'approved'])->assertForbidden();
        config(['commerce.administrator_ids' => [$this->operator->id]]);
        $this->get(self::INBOX)->assertOk();
        $this->postJson(self::INBOX.'/'.$id, ['status' => 'approved'])->assertOk();
        $this->postJson(self::INBOX.'/'.$id, ['status' => 'approved'])->assertOk();
        $this->postJson(self::INBOX.'/'.$id, ['status' => 'declined'])->assertConflict();
        $this->central('status')->assertExactJson(['status' => 'approved']);
        $headers = $this->proof('status');
        $this->scope['tenant'] = (string) Str::uuid();
        $this->postJson(CorePremiumRequests::PATH, ['action' => 'status', ...$this->scope], $headers)->assertForbidden();
        $this->central('status')->assertExactJson(['status' => 'none']);
        $this->assertDatabaseEmpty('ai_core_entitlements');
    }

    public function test_operator_sends_server_scope_and_unpaired_installation_gets_official_pairing_link(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'core-request-');
        try {
            file_put_contents($file, base64_encode($this->key));
            config(['official_modules.commerce_origin' => null, 'official_modules.delivery_key_file' => $file,
                'ai.installation_id' => $this->scope['installation'], 'app.url' => 'https://community.example.test']);
            $pairing = (string) Str::uuid();
            Http::fake([
                'https://platform.aiblue.dev'.CorePremiumRequests::PATH => Http::sequence()
                    ->push(['status' => 'pairing_required'], 409)
                    ->push(['status' => 'pending'])->push(['status' => 'declined']),
                'https://platform.aiblue.dev/official-store/enrollment/v1' => Http::response(['enrollment_id' => $pairing, 'status' => 'pending'], 202),
            ]);
            $this->getJson($this->local)->assertExactJson(['status' => 'none']);
            Http::assertNothingSent();
            $this->postJson($this->local, ['tenant' => (string) Str::uuid()])->assertUnprocessable();
            $this->postJson($this->local)->assertExactJson(['status' => 'pairing_required', 'pairing_url' => 'https://platform.aiblue.dev/official-store/community-enroll#'.$pairing]);
            $this->postJson($this->local)->assertExactJson(['status' => 'pending']);
            $this->getJson($this->local)->assertExactJson(['status' => 'declined']);
            Http::assertSent(fn ($r) => $r->url() === 'https://platform.aiblue.dev'.CorePremiumRequests::PATH && $r->data() === ['action' => 'submit', ...$this->scope]);
            $this->assertDatabaseEmpty('central_core_premium_requests');
        } finally {
            unlink($file);
        }
    }
}
