<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\Commerce\ManualGrantFulfillment;
use App\Platform\Modules\BillingPurchase;
use App\Platform\Modules\ModuleMetadata;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class ManualBillingFulfillmentTest extends TestCase
{
    use DatabaseMigrations;

    private const CENTRAL = 'https://central.example.test';

    private string $installation;

    private string $tenant;

    private string $workspace;

    private string $foreignTenant;

    private string $foreignWorkspace;

    private string $grant;

    private string $directory;

    private string $issuer;

    private string $deliveryPublicKey;

    private int $notBefore;

    private int $expiresAt;

    private User $operator;

    private User $member;

    private User $nonOperator;

    private User $unconfirmedOperator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('aiblue_platform_test', DB::connection('migrator')->getDatabaseName());
        $this->installation = (string) Str::uuid();
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        $this->foreignTenant = (string) Str::uuid();
        $this->foreignWorkspace = (string) Str::uuid();
        $this->grant = (string) Str::uuid();
        $this->notBefore = time() - 10;
        $this->expiresAt = time() + 900;

        DB::connection('migrator')->table('tenants')->insert(['id' => $this->tenant, 'name' => 'Authorized tenant']);
        $this->operator = $this->member('admin', true, true);
        $this->member = $this->member('member', true, true);
        $this->nonOperator = $this->member('admin', false, true);
        $this->unconfirmedOperator = $this->member('admin', true, false);
        DB::connection('migrator')->table('tenants')->insert(['id' => $this->foreignTenant, 'name' => 'Foreign tenant']);
        DB::connection('migrator')->table('workspaces')->insert([
            ['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'Authorized workspace'],
            ['id' => $this->foreignWorkspace, 'tenant_id' => $this->foreignTenant, 'name' => 'Foreign workspace'],
        ]);
        DB::connection('migrator')->table('workspace_memberships')->insert(array_map(
            fn (User $user): array => ['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $user->id],
            [$this->operator, $this->member, $this->nonOperator, $this->unconfirmedOperator],
        ));

        $this->directory = sys_get_temp_dir().'/manual-billing-'.Str::uuid();
        $this->assertTrue(mkdir($this->directory, 0700));
        $this->issuer = sodium_crypto_sign_keypair();
        $delivery = sodium_crypto_sign_keypair();
        $this->deliveryPublicKey = sodium_crypto_sign_publickey($delivery);
        $keyFile = $this->directory.'/delivery.key';
        file_put_contents($keyFile, base64_encode(sodium_crypto_sign_secretkey($delivery)));
        $this->assertTrue(chmod($keyFile, 0600));
        $public = sodium_crypto_sign_publickey($this->issuer);
        config([
            'ai.installation_id' => $this->installation,
            'official_modules.commerce_origin' => self::CENTRAL,
            'official_modules.delivery_key_file' => $keyFile,
            'official_modules.issuer_key' => base64_encode($public),
            'official_modules.issuer_sha256' => hash('sha256', $public),
            'official_modules.rights_directory' => $this->directory,
        ]);
        DB::setDefaultConnection('pgsql');
        $this->assertSame('platform_runtime', DB::selectOne('SELECT current_user AS name')->name);
        $this->assertContextCleared();
    }

    protected function tearDown(): void
    {
        if (isset($this->directory) && is_dir($this->directory)) {
            File::deleteDirectory($this->directory);
        }
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    public function test_operator_lists_and_records_the_same_signed_grant_idempotently(): void
    {
        $proof = $this->proof();
        $this->central($proof);
        $this->signIn($this->operator);

        $this->getJson($this->url())->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('status', 'verified')
            ->assertJsonPath('auto_receive_grant', $this->grant)
            ->assertJsonPath('grants.0.grant_id', $this->grant)
            ->assertJsonMissingPath('grants.0.proof');
        $this->assertContextCleared();

        foreach ([1, 2] as $_) {
            $this->postJson($this->url(true))->assertOk()->assertExactJson(['status' => 'recorded']);
            $this->assertContextCleared();
        }

        $this->assertSame($proof, file_get_contents($this->activeProofPath()));
        $this->assertCount(1, glob($this->directory.'/history/*.import.json'));
        $this->assertSame(0, DB::table('management_events')->where('type', 'module.right.imported.v1')->count());
        // Read the fixture's durable event through the existing inspection role after RLS has closed the request scope.
        $events = DB::connection('migrator')->table('management_events')->where('type', 'module.right.imported.v1')
            ->where('tenant_id', $this->tenant)->where('workspace_id', $this->workspace)->get();
        $this->assertCount(1, $events);
        $this->assertSame($this->operator->id, $events[0]->actor_id);
        $audit = json_decode($events[0]->data, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($this->grant, $audit['grant_id']);
        $this->assertSame(hash('sha256', $proof), $audit['proof_sha256']);
        Http::assertSentCount(3);
    }

    public function test_both_routes_reject_unauthorized_operators_and_scopes(): void
    {
        $this->central($this->proof());
        foreach ([$this->member, $this->nonOperator] as $user) {
            $this->signIn($user);
            $this->assertBothDenied(403);
        }

        // Keep the expired session separate from the current operator's shared GET/POST rate-limit bucket.
        $this->signIn($this->member('admin', true, true), time() - (int) config('auth.password_timeout') - 1);
        $this->assertBothDenied(403);

        $this->signIn($this->operator);
        $this->assertBothDenied(403, $this->foreignTenant, $this->foreignWorkspace);
        $this->assertBothDenied(404, $this->tenant, $this->foreignWorkspace);

        $this->signIn($this->unconfirmedOperator);
        foreach ([false, true] as $receive) {
            $this->requestRoute($receive)->assertRedirect('/settings/security');
            $this->assertContextCleared();
        }

        Http::assertNothingSent();
        $this->assertFileDoesNotExist($this->activeProofPath());
    }

    public function test_incompatible_or_badly_signed_proofs_leave_no_right_and_clear_context(): void
    {
        $incompatible = $this->proof(installation: (string) Str::uuid());
        $foreignSigner = sodium_crypto_sign_keypair();
        $unsignedByIssuer = $this->proof(signer: $foreignSigner);
        $this->central($incompatible, $unsignedByIssuer, $this->proof());
        $this->signIn($this->operator);

        $this->postJson($this->url(true))->assertForbidden()->assertJsonPath('message', 'module_license_scope_invalid');
        $this->assertContextCleared();
        $this->assertFileDoesNotExist($this->activeProofPath());

        $this->postJson($this->url(true))->assertForbidden()->assertJsonPath('message', 'module_license_invalid');
        $this->assertContextCleared();
        $this->assertFileDoesNotExist($this->activeProofPath());

        $this->postJson($this->url(true))->assertOk()->assertExactJson(['status' => 'recorded']);
        $this->assertContextCleared();
        $this->assertCount(1, glob($this->directory.'/history/*.import.json'));
    }

    public function test_receiving_a_proof_requires_the_real_web_csrf_token(): void
    {
        $this->central($this->proof());
        $this->signIn($this->operator);
        $token = Str::random(40);
        $this->withSession(['_token' => $token]);

        // Laravel bypasses CSRF in the test environment. Exercise the same web
        // middleware with the isolation and HTTP stub still owned by this test.
        $environment = $this->app->environment();
        $this->app->instance('env', 'production');
        try {
            $this->postJson($this->url(true))->assertStatus(419);
            $this->assertContextCleared();
            Http::assertNothingSent();

            $this->postJson($this->url(true), [], ['X-CSRF-TOKEN' => $token])->assertOk();
            $this->assertContextCleared();
            Http::assertSentCount(1);
        } finally {
            $this->app->instance('env', $environment);
        }
    }

    private function member(string $role, bool $operator, bool $mfa): User
    {
        $user = User::factory()->create(['is_operator' => $operator, 'two_factor_confirmed_at' => $mfa ? now() : null]);
        DB::connection('migrator')->table('tenant_memberships')->insert([
            'tenant_id' => $this->tenant, 'user_id' => $user->id, 'role' => $role,
        ]);

        return $user;
    }

    private function signIn(User $user, ?int $confirmedAt = null): void
    {
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => $confirmedAt ?? time()]);
    }

    private function assertBothDenied(int $status, ?string $tenant = null, ?string $workspace = null): void
    {
        foreach ([false, true] as $receive) {
            $this->requestRoute($receive, $tenant, $workspace)->assertStatus($status);
            $this->assertContextCleared();
        }
    }

    private function requestRoute(bool $receive, ?string $tenant = null, ?string $workspace = null): TestResponse
    {
        $url = $this->url($receive, $tenant, $workspace);

        return $receive ? $this->postJson($url) : $this->getJson($url);
    }

    private function url(bool $receive = false, ?string $tenant = null, ?string $workspace = null): string
    {
        return '/tenants/'.($tenant ?? $this->tenant).'/workspaces/'.($workspace ?? $this->workspace)
            .'/extensions/manual-fulfillment'.($receive ? '/'.$this->grant : '');
    }

    private function activeProofPath(): string
    {
        return $this->directory.'/'.hash('sha256', BillingPurchase::PRODUCT).'.json';
    }

    private function proof(?string $installation = null, ?string $signer = null): string
    {
        $payload = json_encode([
            'schema_version' => 2, 'product' => 'official-module', 'module_id' => BillingPurchase::PRODUCT,
            'installation_id' => $installation ?? $this->installation, 'versions' => [ModuleMetadata::BILLING_VERSION],
            'not_before' => $this->notBefore, 'expires_at' => $this->expiresAt, 'revoked' => false, 'grant_id' => $this->grant,
            'scope' => ['tenant_ids' => [], 'workspace_ids' => [], 'project_ids' => []],
        ], JSON_THROW_ON_ERROR);

        return json_encode(['payload' => base64_encode($payload), 'signature' => base64_encode(
            sodium_crypto_sign_detached($payload, sodium_crypto_sign_secretkey($signer ?? $this->issuer)),
        )], JSON_THROW_ON_ERROR);
    }

    private function central(string ...$proofs): void
    {
        $grant = [
            'installation_id' => $this->installation, 'tenant_id' => $this->tenant, 'workspace_id' => $this->workspace,
            'grant_id' => $this->grant, 'product_id' => BillingPurchase::PRODUCT, 'version' => ModuleMetadata::BILLING_VERSION,
            'state' => 'issued', 'not_before' => $this->notBefore, 'expires_at' => $this->expiresAt,
        ];
        $reply = ['schema' => ManualGrantFulfillment::SCHEMA, ...$grant];
        $query = ManualGrantFulfillment::query($this->installation, $this->tenant, $this->workspace);
        $index = 0;
        $nonces = [];
        Http::preventStrayRequests()->fake([
            self::CENTRAL.ManualGrantFulfillment::PATH.'*' => function (Request $request) use ($grant, $reply, $query, $proofs, &$index, &$nonces) {
                $this->assertSame('GET', $request->method());
                $this->assertSame($this->tenant, app(TenantContext::class)->tenantId());
                $this->assertSame($this->operator->id, app(TenantContext::class)->userId());
                $this->assertSame($this->tenant, DB::selectOne("select current_setting('platform.tenant_id', true) as value")->value);

                $time = $request->header('X-AiBlue-Time')[0];
                $nonce = $request->header('X-AiBlue-Nonce')[0];
                $signature = base64_decode($request->header('X-AiBlue-Signature')[0], true);
                $this->assertNotContains($nonce, $nonces);
                $nonces[] = $nonce;
                if ($request->url() === self::CENTRAL.ManualGrantFulfillment::PATH.'?'.$query) {
                    $message = ManualGrantFulfillment::message($query, $time, $nonce);
                    $this->assertTrue(is_string($signature) && sodium_crypto_sign_verify_detached($signature, $message, $this->deliveryPublicKey));

                    return Http::response([...$reply, 'grants' => [$grant]]);
                }

                $proofQuery = $query.'&grant='.$this->grant;
                $this->assertSame(self::CENTRAL.ManualGrantFulfillment::PROOF_PATH.'?'.$proofQuery, $request->url());
                $message = ManualGrantFulfillment::proofMessage($proofQuery, $time, $nonce);
                $this->assertTrue(is_string($signature) && sodium_crypto_sign_verify_detached($signature, $message, $this->deliveryPublicKey));

                return Http::response([...$reply, 'proof' => $proofs[min($index++, count($proofs) - 1)]]);
            },
        ]);
    }

    private function assertContextCleared(): void
    {
        $this->assertFalse(app(TenantContext::class)->isActive());
        $setting = DB::selectOne("select current_setting('platform.tenant_id', true) as value")->value;
        $this->assertTrue($setting === null || $setting === '', 'PostgreSQL tenant scope remained bound');
        $setting = DB::selectOne("select current_setting('platform.user_id', true) as value")->value;
        $this->assertTrue($setting === null || $setting === '', 'PostgreSQL actor scope remained bound');
    }
}
