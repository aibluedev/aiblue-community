<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\AI\Profiles;
use App\Platform\Modules\BillingPurchase;
use App\Platform\Modules\ModuleMetadata;
use App\Platform\Modules\ModuleRights;
use App\Platform\Modules\OfficialModules;
use App\Platform\Modules\PurchasedLicenseDelivery;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class OfficialModulesTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]))->withSession(['auth.password_confirmed_at' => time()]);
        config(['official_modules.compiled' => ['official.fixture' => ['id' => 'official.fixture', 'version' => '1.0.0', 'commercial' => false]]]);
        DB::setDefaultConnection('pgsql');
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function revision(): string
    {
        return DB::table('official_module_states')->where('id', 'official.fixture')->value('revision');
    }

    public function test_actual_persistent_lifecycle_and_runtime_entry_gate(): void
    {
        $m = app(OfficialModules::class);
        $m->install('official.fixture');
        $m->install('official.fixture');
        $this->assertSame(1, DB::table('official_module_states')->count());
        $m->activate('official.fixture', $this->revision());
        $m->assertActive('official.fixture');
        $m->deactivate('official.fixture', $this->revision());
        $this->assertFalse(DB::table('official_module_states')->value('active'));
        config(['official_modules.compiled' => ['official.fixture' => ['id' => 'official.fixture', 'version' => '1.1.0', 'commercial' => false]]]);
        $m->update('official.fixture', $this->revision());
        $this->assertSame('1.1.0', DB::table('official_module_states')->value('version'));
        $m->activate('official.fixture', $this->revision());
        $m->assertActive('official.fixture');
        $this->assertSame(1, DB::table('official_module_states')->count());
    }

    public function test_inactive_code_cannot_execute(): void
    {
        app(OfficialModules::class)->install('official.fixture');
        $this->expectException(HttpException::class);
        app(OfficialModules::class)->assertActive('official.fixture');
    }

    public function test_commercial_code_cannot_activate_without_separate_right(): void
    {
        config(['official_modules.compiled' => ['official.fixture' => ['id' => 'official.fixture', 'version' => '1.0.0', 'commercial' => true]]]);
        app(OfficialModules::class)->install('official.fixture');
        $this->expectException(HttpException::class);
        app(OfficialModules::class)->activate('official.fixture', $this->revision());
    }

    public function test_billing_maintenance_delivery_preserves_the_original_lifetime_right(): void
    {
        $operator = auth()->user();
        $installation = (string) Str::uuid();
        $tenant = (string) Str::uuid();
        $workspace = (string) Str::uuid();
        $order = (string) Str::uuid();
        $setup = DB::connection('migrator');
        $setup->table('tenants')->insert(['id' => $tenant, 'name' => 'Synthetic tenant']);
        $setup->table('workspaces')->insert(['id' => $workspace, 'tenant_id' => $tenant, 'name' => 'Synthetic workspace']);
        $setup->table('tenant_memberships')->insert(['tenant_id' => $tenant, 'user_id' => $operator->id, 'role' => 'admin']);
        $setup->table('workspace_memberships')->insert(['tenant_id' => $tenant, 'workspace_id' => $workspace, 'user_id' => $operator->id]);
        $project = app(TenantContext::class)->run($operator->id, $tenant, fn () => app(Profiles::class)->create($workspace, 'Renewal fixture', 'writing'));
        $dir = sys_get_temp_dir().'/maintenance-SIMULATED-'.Str::uuid();
        mkdir($dir, 0700);
        try {
            $issuer = sodium_crypto_sign_keypair();
            $destination = sodium_crypto_sign_keypair();
            $issuerPublic = sodium_crypto_sign_publickey($issuer);
            $sign = function (array $claims) use ($issuer): string {
                $payload = json_encode($claims, JSON_THROW_ON_ERROR);

                return json_encode(['payload' => base64_encode($payload), 'signature' => base64_encode(
                    sodium_crypto_sign_detached($payload, sodium_crypto_sign_secretkey($issuer)))], JSON_THROW_ON_ERROR);
            };
            $version = ModuleMetadata::BILLING_VERSION;
            $issued = time() - 400 * 86400;
            $grantId = (string) Str::uuid();
            $deadline = BillingPurchase::updatesUntil($issued);
            $base = $sign(['schema_version' => 3, 'product' => 'official-module', 'module_id' => BillingPurchase::PRODUCT,
                'installation_id' => $installation, 'versions' => [$version], 'grant_id' => $grantId, 'not_before' => $issued,
                'expires_at' => null, 'revoked' => false, 'updates_until' => $deadline]);
            file_put_contents($dir.'/right', $base);
            file_put_contents($dir.'/delivery', base64_encode(sodium_crypto_sign_secretkey($destination)));
            chmod($dir.'/delivery', 0600);
            config(['ai.installation_id' => $installation, 'official_modules.rights' => [BillingPurchase::PRODUCT => $dir.'/right'],
                'official_modules.rights_directory' => $dir, 'official_modules.delivery_key_file' => $dir.'/delivery',
                'official_modules.commerce_origin' => 'http://localhost:9999', 'official_modules.issuer_key' => base64_encode($issuerPublic),
                'official_modules.issuer_sha256' => hash('sha256', $issuerPublic)]);
            $paidAt = time() - 60;
            $period = BillingPurchase::maintenancePeriod($paidAt, $deadline);
            $renewal = ['schema_version' => 1, 'product' => 'official-billing-maintenance', 'installation_id' => $installation,
                'grant_id' => $grantId, 'renewal_id' => (string) Str::uuid(), 'paid_at' => $paidAt,
                'previous_until' => $deadline, ...$period];
            $proof = null;
            Http::preventStrayRequests();
            $endpoint = 'http://localhost:9999/official-store/delivery/billing-maintenance';
            Http::fake([$endpoint => function () use (&$proof) {
                return $proof === null ? Http::response([], 202) : Http::response(['proof' => $proof]);
            }]);
            $url = '/tenants/'.$tenant.'/workspaces/'.$workspace.'/projects/'.$project.'/extensions/billing-maintenance/'.$order;
            $this->postJson($url)->assertStatus(202)->assertExactJson(['imported' => false]);
            $proof = $sign([...$renewal, 'grant_id' => (string) Str::uuid()]);
            $this->postJson($url)->assertForbidden();
            $proof = $sign([...$renewal, 'expires_at' => $period['expires_at'] + 1]);
            $this->postJson($url)->assertForbidden();
            $proof = $sign($renewal);
            $this->postJson($url)->assertOk()->assertExactJson(['imported' => true]);
            $this->postJson($url)->assertOk()->assertExactJson(['imported' => true]);
            $this->assertCount(1, glob($dir.'/history/*.import.json'));
            $this->assertSame($base, file_get_contents($dir.'/right'));
            $this->assertNull(app(ModuleRights::class)->metadata(BillingPurchase::PRODUCT, $version)['expires_at']);
            Http::assertSent(function ($request) use ($endpoint, $installation, $order, $destination) {
                $message = PurchasedLicenseDelivery::message($installation, $order, BillingPurchase::MAINTENANCE, $request['time'], $request['nonce']);

                return $request->url() === $endpoint && $request['installation'] === $installation && $request['order'] === $order
                    && sodium_crypto_sign_verify_detached(base64_decode($request['signature'], true), $message, sodium_crypto_sign_publickey($destination));
            });
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_http_lifecycle_stale_revision_and_member_boundaries(): void
    {
        $this->postJson('/operator/modules/official.fixture', ['action' => 'register'])->assertOk();
        $revision = $this->revision();
        $this->postJson('/operator/modules/official.fixture', ['action' => 'activate', 'revision' => $revision])->assertOk();
        $this->postJson('/operator/modules/official.fixture', ['action' => 'deactivate', 'revision' => $revision])->assertStatus(409);
        $this->getJson('/operator/modules')->assertOk()->assertJsonPath('modules.0.active', true);
        $this->actingAs(User::factory()->create());
        $this->getJson('/operator/modules')->assertForbidden();
        $this->postJson('/operator/modules/official.fixture', ['action' => 'register'])->assertForbidden();
    }

    public function test_separate_signed_module_right_survives_code_update_without_core_license(): void
    {
        $dir = sys_get_temp_dir().'/aiblue-module-right-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $path = $dir.'/right.json';
        $keys = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($keys);
        $private = sodium_crypto_sign_secretkey($keys);
        $grant = ['schema_version' => 1, 'product' => 'official-module', 'module_id' => 'official.fixture', 'installation_id' => 'SIMULATED-installation', 'versions' => ['1.0.0', '1.1.0'], 'not_before' => time() - 60, 'expires_at' => time() + 3600, 'revoked' => false];
        $save = function (array $g) use ($path, $private) {
            $raw = json_encode($g, JSON_THROW_ON_ERROR);
            file_put_contents($path, json_encode(['payload' => base64_encode($raw), 'signature' => base64_encode(sodium_crypto_sign_detached($raw, $private))], JSON_THROW_ON_ERROR));
        };
        try {
            $save($grant);
            config(['ai.installation_id' => 'SIMULATED-installation', 'official_modules.rights' => ['official.fixture' => $path], 'official_modules.issuer_key' => base64_encode($public), 'official_modules.issuer_sha256' => hash('sha256', $public), 'official_modules.compiled' => ['official.fixture' => ['id' => 'official.fixture', 'version' => '1.0.0', 'commercial' => true]]]);
            $m = app(OfficialModules::class);
            $m->install('official.fixture');
            $m->activate('official.fixture', $this->revision());
            $m->assertActive('official.fixture');
            config(['official_modules.compiled' => ['official.fixture' => ['id' => 'official.fixture', 'version' => '1.1.0', 'commercial' => true]]]);
            $m->update('official.fixture', $this->revision());
            $m->assertActive('official.fixture');
            $this->assertTrue(DB::table('official_module_states')->value('active'));
            $this->assertSame(0, DB::table('ai_core_entitlements')->count());
            foreach ([['revoked' => true], ['expires_at' => time() - 1], ['installation_id' => 'foreign'], ['product' => 'core-premium'], ['versions' => ['9.0.0']]] as $invalid) {
                $save([...$grant, ...$invalid]);
                try {
                    $m->assertActive('official.fixture');
                    $this->fail('Invalid module right was accepted');
                } catch (HttpException $e) {
                    $this->assertSame(403, $e->getStatusCode());
                }
            }
        } finally {
            unlink($path);
            rmdir($dir);
        }
    }

    public function test_member_cannot_install(): void
    {
        $this->actingAs(User::factory()->create());
        $this->expectException(HttpException::class);
        app(OfficialModules::class)->install('official.fixture');
    }
}
