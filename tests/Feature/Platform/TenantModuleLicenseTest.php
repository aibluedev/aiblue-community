<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\AI\Profiles;
use App\Platform\Modules\LifetimeModuleProducts;
use App\Platform\Modules\ModuleRights;
use App\Platform\Modules\TenantModuleLicenses;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class TenantModuleLicenseTest extends TestCase
{
    use DatabaseMigrations;

    public function test_one_purchase_multiple_destinations_isolation_and_revocation(): void
    {
        Http::preventStrayRequests();
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $tenants = [];
        $workspaces = [];
        foreach (range(0, 1) as $i) {
            $tenants[$i] = $tenant = (string) Str::uuid();
            $workspaces[$i] = $workspace = (string) Str::uuid();
            DB::table('tenants')->insert(['id' => $tenant, 'name' => 'Fixture tenant']);
            DB::table('workspaces')->insert(['id' => $workspace, 'tenant_id' => $tenant, 'name' => 'Fixture workspace']);
            foreach ([[$owner, 'admin'], [$member, 'member']] as [$user, $role]) {
                DB::table('tenant_memberships')->insert(['tenant_id' => $tenant, 'user_id' => $user->id, 'role' => $role]);
                DB::table('workspace_memberships')->insert(['tenant_id' => $tenant, 'workspace_id' => $workspace, 'user_id' => $user->id]);
            }
        }
        $additional = (string) Str::uuid();
        DB::table('workspaces')->insert(['id' => $additional, 'tenant_id' => $tenants[0], 'name' => 'Second workspace']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $tenants[0], 'workspace_id' => $additional, 'user_id' => $owner->id]);
        DB::setDefaultConnection('pgsql');
        $keys = sodium_crypto_sign_keypair();
        $key = sodium_crypto_sign_publickey($keys);
        $installation = (string) Str::uuid();
        config(['ai.installation_id' => $installation, 'official_modules.issuer_key' => base64_encode($key), 'official_modules.issuer_sha256' => hash('sha256', $key)]);
        $product = LifetimeModuleProducts::CALENDAR;
        $order = (string) Str::uuid();
        $payload = ['product' => TenantModuleLicenses::PURPOSE, 'tenant_id' => $tenants[0], 'installation_id' => $installation,
            'module_id' => $product, 'versions' => ['0.1.0'], 'grant_id' => (string) Str::uuid(), 'order_id' => $order,
            'not_before' => time() - 1, 'expires_at' => null, 'revoked' => false];
        $sign = function (array $p) use ($keys) {
            $json = json_encode($p, JSON_THROW_ON_ERROR);

            return json_encode(['payload' => base64_encode($json), 'signature' => base64_encode(sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($keys)))], JSON_THROW_ON_ERROR);
        };
        $grant = $sign($payload);
        $revocation = $sign([...$payload, 'revoked' => true]);
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
        $deliveryKey = tempnam(sys_get_temp_dir(), 'tenant-license-test-');
        try {
            file_put_contents($deliveryKey, base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
            config(['official_modules.delivery_key_file' => $deliveryKey, 'official_modules.commerce_origin' => 'https://central.example.test']);
            Http::fake(["https://central.example.test/official-store/delivery/module/$product" => Http::response(['proof' => $grant])]);
            $this->postJson("/tenants/{$tenants[0]}/extensions/purchases/$product/$order")->assertOk()->assertJsonPath('status', 'imported');
        } finally {
            unlink($deliveryKey);
        }
        $service = app(TenantModuleLicenses::class);
        $ctx = app(TenantContext::class);
        $workspace = $workspaces[0];
        $projects = $ctx->run($owner->id, $tenants[0], function () use ($workspace, $service, $grant, $product, $order) {
            $this->assertSame('imported', $service->receive($grant, $product, $order));
            $this->assertSame('imported', $service->receive($grant, $product, $order));
            $this->assertSame(1, DB::table('tenant_module_licenses')->count());
            $a = app(Profiles::class)->create($workspace, 'A', 'writing');
            $b = app(Profiles::class)->create($workspace, 'B', 'writing');
            $this->assertNull($service->assigned($product, '0.1.0', $workspace, $a));
            $service->assign($product, $workspace, $a, true);
            app(ModuleRights::class)->assertAllowed($product, '0.1.0', $workspace, $a);
            $this->assertNull($service->assigned($product, '0.1.0', $workspace, $b));
            $service->assign($product, $workspace, null, true);
            $this->assertNotNull($service->assigned($product, '0.1.0', $workspace, $b));
            $service->assign($product, $workspace, null, false);
            $this->assertNull($service->assigned($product, '0.1.0', $workspace, $b));
            $this->assertNotNull($service->assigned($product, '0.1.0', $workspace, $a));

            return [$a, $b];
        });
        $ctx->run($owner->id, $tenants[1], function () {
            $this->assertSame(0, DB::table('tenant_module_licenses')->count());
            $this->assertSame(0, DB::table('tenant_module_assignments')->count());
        });
        $this->withoutVite();
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
        $url = "/tenants/{$tenants[0]}/workspaces/$additional/extensions/access";
        $this->get($url)->assertOk();
        $this->postJson("$url/$product", ['project_id' => null, 'enabled' => true])->assertNoContent();
        $this->postJson("$url/$product", ['project_id' => null, 'enabled' => true])->assertNoContent();
        $ctx->run($owner->id, $tenants[0], function () use ($service, $product, $additional) {
            $this->assertNotNull($service->assigned($product, '0.1.0', $additional, null));
            $this->assertSame(1, DB::table('management_events')->where('workspace_id', $additional)->where('type', 'module.assignment.granted')->count());
        });
        $this->actingAs($member)->get($url)->assertForbidden();
        $this->postJson("$url/$product", ['project_id' => null, 'enabled' => false])->assertForbidden();
        foreach ([
            fn () => $ctx->run($owner->id, $tenants[1], fn () => $service->receive($grant, $product, $order)),
            fn () => $ctx->run($member->id, $tenants[0], fn () => $service->assign($product, $workspace, null, true)),
            fn () => $ctx->run($owner->id, $tenants[0], fn () => $service->assign($product, $workspaces[1], null, true)),
        ] as $denied) {
            try {
                $denied();
                $this->fail('Scope escalation succeeded');
            } catch (HttpExceptionInterface $e) {
                $this->assertContains($e->getStatusCode(), [403, 404]);
            }
        }
        $ctx->run($owner->id, $tenants[0], function () use ($service, $revocation, $grant, $product, $order, $workspace, $projects) {
            $this->assertSame('revoked', $service->receive($revocation, $product, $order));
            $this->assertSame('revoked', $service->receive($grant, $product, $order));
            $this->assertNull($service->assigned($product, '0.1.0', $workspace, $projects[0]));
        });
        Http::assertSentCount(1);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }
}
