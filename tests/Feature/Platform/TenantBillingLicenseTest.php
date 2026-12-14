<?php

namespace Tests\Feature\Platform;

use App\Contracts\BillingHost;
use App\Contracts\HostedStorefront;
use App\Models\User;
use App\Platform\Commerce\TenantBillingProtocol;
use App\Platform\Commerce\TenantBillingPurchase;
use App\Platform\Modules\BillingPurchase;
use App\Platform\Modules\ModuleMetadata;
use App\Platform\Modules\ModuleRights;
use App\Platform\Modules\OfficialModules;
use App\Platform\Modules\TenantBillingLicense;
use App\Platform\Modules\TenantModuleLicenses;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

/** Synthetic issuer/authentication fixtures; no provider, package installation or real MFA. */
final class TenantBillingLicenseTest extends TestCase
{
    use DatabaseMigrations;

    private function denied(callable $operation, int $status = 403): void
    {
        try {
            $operation();
            $this->fail('Unauthorized tenant Billing operation succeeded');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }

    public function test_tenant_billing_assignment_replay_revocation_and_legacy_right_are_separate(): void
    {
        Http::preventStrayRequests();
        $buyer = User::factory()->create(['is_operator' => false, 'two_factor_confirmed_at' => now()]);
        $member = User::factory()->create();
        $operator = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $tenants = $workspaces = [];
        foreach (range(0, 2) as $i) {
            $tenant = $tenants[$i] = (string) Str::uuid();
            $workspace = $workspaces[$i] = (string) Str::uuid();
            DB::table('tenants')->insert(['id' => $tenant, 'name' => 'Synthetic license tenant']);
            DB::table('workspaces')->insert(['id' => $workspace, 'tenant_id' => $tenant, 'name' => 'Synthetic license workspace']);
            foreach ([[$buyer, 'admin'], [$member, 'member'], [$operator, 'admin']] as [$user, $role]) {
                DB::table('tenant_memberships')->insert(['tenant_id' => $tenant, 'user_id' => $user->id, 'role' => $role]);
                DB::table('workspace_memberships')->insert(['tenant_id' => $tenant, 'workspace_id' => $workspace, 'user_id' => $user->id]);
            }
        }
        $installation = (string) Str::uuid();
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        $sign = static function (array $payload) use ($pair): string {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);

            return json_encode(['payload' => base64_encode($json), 'signature' => base64_encode(sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($pair)))], JSON_THROW_ON_ERROR);
        };
        $start = time() - 10;
        $legacy = $sign(['schema_version' => 3, 'product' => 'official-module', 'module_id' => BillingPurchase::PRODUCT,
            'installation_id' => $installation, 'grant_id' => (string) Str::uuid(), 'versions' => [ModuleMetadata::BILLING_VERSION],
            'not_before' => $start, 'expires_at' => null, 'updates_until' => BillingPurchase::updatesUntil($start), 'revoked' => false]);
        $directory = sys_get_temp_dir().'/tenant-billing-profile-'.Str::uuid();
        mkdir($directory, 0700);
        file_put_contents($directory.'/legacy.json', $legacy);
        chmod($directory.'/legacy.json', 0600);
        config(['official_modules.tenant_billing_enabled' => true, 'ai.installation_id' => $installation, 'official_modules.issuer_key' => base64_encode($public),
            'official_modules.issuer_sha256' => hash('sha256', $public), 'official_modules.rights' => [BillingPurchase::PRODUCT => $directory.'/legacy.json'],
            'official_modules.compiled' => [BillingPurchase::PRODUCT => ['id' => BillingPurchase::PRODUCT, 'version' => ModuleMetadata::BILLING_VERSION, 'commercial' => true, 'requires_core' => false]]]);
        // Explicit operator-prepared code fixture; a tenant grant never performs this operation.
        DB::table('official_module_states')->insert(['id' => BillingPurchase::PRODUCT, 'version' => ModuleMetadata::BILLING_VERSION,
            'active' => true, 'revision' => (string) Str::uuid(), 'updated_at' => now()]);
        $order = (string) Str::uuid();
        $payload = ['product' => TenantBillingLicense::PURPOSE, 'module_id' => BillingPurchase::PRODUCT,
            'tenant_id' => $tenants[0], 'installation_id' => $installation, 'grant_id' => (string) Str::uuid(), 'order_id' => $order,
            'versions' => [ModuleMetadata::BILLING_VERSION], 'not_before' => $start, 'expires_at' => null,
            'revoked' => false, 'updates_until' => BillingPurchase::updatesUntil($start)];
        $proof = $sign($payload);
        file_put_contents($directory.'/delivery', base64_encode(sodium_crypto_sign_secretkey($pair)));
        chmod($directory.'/delivery', 0600);
        config(['official_modules.commerce_origin' => 'http://localhost:9999', 'official_modules.commerce_catalog_mode' => 'sandbox',
            'official_modules.delivery_key_file' => $directory.'/delivery']);
        Http::fake(function ($request) use ($proof, $public, $installation, $tenants) {
            $body = $request->data();
            $this->assertSame($installation, $body['installation']);
            $this->assertSame($tenants[0], $body['tenant']);
            $this->assertSame('proof', $body['action']);
            $this->assertSame(TenantBillingProtocol::key($installation, 'sandbox', $tenants[0]), $body['request_key']);
            $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($request->header('X-AiBlue-Signature')[0]),
                TenantBillingProtocol::message($body, $request->header('X-AiBlue-Time')[0], $request->header('X-AiBlue-Nonce')[0]), $public));

            return Http::response(['proof' => $proof]);
        });
        $revocation = $sign([...$payload, 'revoked' => true]);
        DB::setDefaultConnection('pgsql');
        $this->actingAs($buyer)->withSession(['auth.password_confirmed_at' => time()]);
        $context = app(TenantContext::class);
        $licenses = app(TenantModuleLicenses::class);
        try {
            $context->run($buyer->id, $tenants[0], function () use ($licenses, $proof, $order, $workspaces, $start) {
                $this->denied(fn () => app(BillingHost::class)->authorize($workspaces[0], true));
                $this->assertSame('imported', app(TenantBillingPurchase::class)->claim($workspaces[0], $order));
                $this->assertSame('imported', $licenses->receive($proof, BillingPurchase::PRODUCT, $order));
                $this->assertSame(1, DB::table('tenant_module_licenses')->count());
                $this->denied(fn () => app(ModuleRights::class)->assertAllowed(BillingPurchase::PRODUCT, ModuleMetadata::BILLING_VERSION, $workspaces[0]));
                $licenses->assign(BillingPurchase::PRODUCT, $workspaces[0], null, true);
                $licenses->assign(BillingPurchase::PRODUCT, $workspaces[0], null, true);
                app(BillingHost::class)->authorize($workspaces[0], true);
                app(OfficialModules::class)->assertActive(BillingPurchase::PRODUCT, $workspaces[0]);
                $this->assertSame(1, DB::table('tenant_module_assignments')->count());
                $this->assertSame(1, DB::table('management_events')->where('type', 'module.assignment.granted')->count());
                $display = $licenses->listing($workspaces[0])[0];
                $this->assertSame('workspace', $display['assignment_scope']);
                $this->assertSame('Synthetic license tenant', $display['recipient']);
                $this->assertSame(gmdate(DATE_ATOM, $start), $display['valid_from']);
                $this->assertNull($display['valid_until']);
                $this->assertSame(gmdate(DATE_ATOM, BillingPurchase::updatesUntil($start)), $display['updates_until']);
                $this->assertSame([null], $display['assigned']);
                $this->assertArrayNotHasKey('envelope', $display);
                $this->denied(fn () => $licenses->assign(BillingPurchase::PRODUCT, $workspaces[0], (string) Str::uuid(), true), 422);
            });
            $context->run($buyer->id, $tenants[1], function () use ($licenses, $proof, $order, $workspaces) {
                $this->assertFalse($licenses->hasPurchase(BillingPurchase::PRODUCT));
                $this->assertNull($licenses->assigned(BillingPurchase::PRODUCT, ModuleMetadata::BILLING_VERSION, $workspaces[1], null));
                $this->denied(fn () => $licenses->receive($proof, BillingPurchase::PRODUCT, $order));
                $this->denied(fn () => app(BillingHost::class)->authorize($workspaces[1], true));
                $this->assertSame(0, DB::table('tenant_module_licenses')->count());
                $this->assertSame([], $licenses->listing($workspaces[1]));
            });
            $this->actingAs($member)->withSession(['auth.password_confirmed_at' => time()]);
            $this->denied(fn () => $context->run($member->id, $tenants[0], fn () => app(BillingHost::class)->authorize($workspaces[0], true)));
            $this->actingAs($buyer)->withSession(['auth.password_confirmed_at' => 0]);
            $this->denied(fn () => $context->run($buyer->id, $tenants[0], fn () => $licenses->receive($proof, BillingPurchase::PRODUCT, $order)));
            $this->withSession(['auth.password_confirmed_at' => time()]);
            $context->run($buyer->id, $tenants[0], function () use ($licenses, $revocation, $proof, $order, $workspaces) {
                $this->assertSame('revoked', $licenses->receive($revocation, BillingPurchase::PRODUCT, $order));
                $this->assertSame('revoked', $licenses->receive($proof, BillingPurchase::PRODUCT, $order));
                $this->assertTrue($licenses->listing($workspaces[0])[0]['revoked']);
                $this->assertNull($licenses->assigned(BillingPurchase::PRODUCT, ModuleMetadata::BILLING_VERSION, $workspaces[0], null));
                // The valid historical installation file cannot revive the revoked tenant purchase.
                $this->denied(fn () => app(ModuleRights::class)->assertAllowed(BillingPurchase::PRODUCT, ModuleMetadata::BILLING_VERSION, $workspaces[0]));
                app(BillingHost::class)->authorize($workspaces[0], true); // own historical read/export
                $this->denied(fn () => $licenses->assign(BillingPurchase::PRODUCT, $workspaces[0], null, true));
            });
            $this->actingAs($operator)->withSession(['auth.password_confirmed_at' => time()]);
            $context->run($operator->id, $tenants[2], function () use ($workspaces) {
                app(BillingHost::class)->authorize($workspaces[2], true);
                app(ModuleRights::class)->assertAllowed(BillingPurchase::PRODUCT, ModuleMetadata::BILLING_VERSION, $workspaces[2]);
            });
            $this->assertSame(hash('sha256', $legacy), hash_file('sha256', $directory.'/legacy.json'));
            $this->assertFalse($buyer->fresh()->is_operator);
            Http::assertSentCount(1);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_hosted_tenant_cannot_buy_independent_billing_but_keeps_read_only_history(): void
    {
        Http::preventStrayRequests();
        $buyer = User::factory()->create(['is_operator' => false, 'two_factor_confirmed_at' => now()]);
        $tenant = (string) Str::uuid();
        $workspace = (string) Str::uuid();
        $order = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $tenant, 'name' => 'Hosted synthetic tenant']);
        DB::table('workspaces')->insert(['id' => $workspace, 'tenant_id' => $tenant, 'name' => 'Hosted workspace']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $tenant, 'user_id' => $buyer->id, 'role' => 'admin']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $tenant, 'workspace_id' => $workspace, 'user_id' => $buyer->id]);
        $directory = sys_get_temp_dir().'/tenant-billing-hosted-'.Str::uuid();
        mkdir($directory, 0700);
        $pair = sodium_crypto_sign_keypair();
        file_put_contents($directory.'/delivery', base64_encode(sodium_crypto_sign_secretkey($pair)));
        chmod($directory.'/delivery', 0600);
        config(['ai.installation_id' => (string) Str::uuid(), 'official_modules.commerce_origin' => 'http://localhost:9999',
            'official_modules.commerce_catalog_mode' => 'sandbox', 'official_modules.delivery_key_file' => $directory.'/delivery']);
        app()->instance(HostedStorefront::class, new class implements HostedStorefront
        {
            public function tierForTenant(string $tenant): ?string
            {
                return 'hosted.standard';
            }
        });
        Http::fake(function ($request) use ($order) {
            return Http::response(match ($request['action']) {
                'review' => ['order' => null],
                'status' => ['order' => ['id' => $order, 'state' => 'checkout_open', 'checkout_url' => 'https://checkout.stripe.com/SYNTHETIC', 'embedded_checkout' => true]],
                'proof' => ['proof' => null],
                default => throw new \RuntimeException('Unexpected billing request'),
            });
        });
        DB::setDefaultConnection('pgsql');
        $this->actingAs($buyer)->withSession(['auth.password_confirmed_at' => time()]);
        try {
            app(TenantContext::class)->run($buyer->id, $tenant, function () use ($workspace, $order) {
                $purchase = app(TenantBillingPurchase::class);
                foreach (['start', 'checkout', 'token'] as $action) {
                    $this->denied(fn () => $purchase->request($workspace, $action, $order));
                }
                Http::assertNothingSent();
                $this->denied(fn () => $purchase->request($workspace, 'review'));
                $history = $purchase->request($workspace, 'status', $order);
                $this->assertSame($order, $history['order']['id']);
                $this->assertNull($history['order']['checkout_url']);
                $this->assertFalse($history['order']['embedded_checkout']);
                $this->assertTrue($history['order']['checkout_delivery_unavailable']);
                $this->assertSame(['proof' => null], $purchase->request($workspace, 'proof', $order));
            });
            Http::assertSentCount(3);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_native_return_reads_the_original_order_without_checkout_or_access_grant(): void
    {
        $this->withoutVite();
        Http::preventStrayRequests();
        $buyer = User::factory()->create(['is_operator' => false, 'two_factor_confirmed_at' => now()]);
        $tenant = (string) Str::uuid();
        $workspace = (string) Str::uuid();
        $order = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $tenant, 'name' => 'Synthetic return tenant']);
        DB::table('workspaces')->insert(['id' => $workspace, 'tenant_id' => $tenant, 'name' => 'Return workspace']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $tenant, 'user_id' => $buyer->id, 'role' => 'admin']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $tenant, 'workspace_id' => $workspace, 'user_id' => $buyer->id]);
        $directory = sys_get_temp_dir().'/tenant-billing-return-'.Str::uuid();
        mkdir($directory, 0700);
        $pair = sodium_crypto_sign_keypair();
        file_put_contents($directory.'/delivery', base64_encode(sodium_crypto_sign_secretkey($pair)));
        chmod($directory.'/delivery', 0600);
        config(['ai.installation_id' => (string) Str::uuid(), 'official_modules.commerce_origin' => 'https://store.example.test',
            'official_modules.commerce_catalog_mode' => 'live', 'official_modules.delivery_key_file' => $directory.'/delivery']);
        $state = 'paid';
        Http::fake(function ($request) use ($order, &$state) {
            $this->assertSame('status', $request['action']);
            $this->assertSame(TenantBillingProtocol::PATH, parse_url($request->url(), PHP_URL_PATH));
            $this->assertSame('live', $request['mode']);
            if ($request['order'] !== $order) {
                return Http::response([], 404);
            }

            return Http::response(['order' => ['id' => $order, 'state' => $state, 'buyer' => true,
                'embedded_checkout' => false, 'checkout_delivery_unavailable' => false, 'checkout_url' => null,
                'fulfillments' => $state === 'paid' ? [['id' => 'SYNTHETIC-fulfillment', 'state' => 'issued', 'payment_status' => 'clear']] : []],
                'quote' => ['product_id' => BillingPurchase::PRODUCT, 'name' => 'Synthetic Billing', 'seller' => 'Synthetic seller',
                    'test_only' => false, 'amount' => 59500, 'currency' => 'BRL', 'months' => null, 'renewal' => BillingPurchase::DISCLOSURE]]);
        });
        $this->actingAs($buyer)->withSession(['auth.password_confirmed_at' => time()]);
        $url = "/tenants/$tenant/workspaces/$workspace/extensions/billing-purchase";
        try {
            foreach (['paid', 'paid', 'checkout_open', 'uncertain'] as $status) {
                $state = $status;
                $this->get($url.'?order='.$order)->assertOk()
                    ->assertHeader('Cache-Control', 'no-store, private')
                    ->assertInertia(fn ($page) => $page->component('extensions/tenant-billing-purchase')
                        ->where('purchase.order.id', $order)->where('purchase.order.state', $status)
                        ->where('tenant', $tenant)->where('workspace', $workspace)
                        ->missing('purchase.clientSecret')->missing('purchase.proof'));
            }
            $this->get($url.'?order='.Str::uuid())->assertNotFound();
            $this->getJson($url.'?order=invalid')->assertUnprocessable();
            Http::assertSentCount(5);
            $this->assertSame(0, DB::table('tenant_module_licenses')->count());
            $this->assertSame(0, DB::table('tenant_module_assignments')->count());
            $this->assertFalse($buyer->fresh()->is_operator);
            $this->get('/tenants/'.Str::uuid()."/workspaces/$workspace/extensions/billing-purchase?order=$order")->assertForbidden();
            $buyer->forceFill(['two_factor_confirmed_at' => null])->save();
            $this->get($url.'?order='.$order)->assertForbidden();
            Http::assertSentCount(5);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }
}
