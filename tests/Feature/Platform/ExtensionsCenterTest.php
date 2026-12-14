<?php

namespace Tests\Feature\Platform;

use App\Contracts\OfficialProductOffers;
use App\Models\User;
use App\Platform\AI\Profiles;
use App\Platform\AI\Scope;
use App\Platform\Modules\ExtensionsCenter;
use App\Platform\Modules\ModuleMetadata;
use App\Platform\Modules\OfficialModules;
use App\Platform\Products\ProductCatalog;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/** PostgreSQL/forced-RLS acceptance, separate from the in-memory commerce kernel. */
final class ExtensionsCenterTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private string $tenant;

    private string $workspace;

    private string $project;

    private string $dir;

    private string $envelope;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->owner = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'SIMULATED extension tenant']);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'SIMULATED extension workspace']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $this->owner->id, 'role' => 'admin']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $this->owner->id]);
        DB::setDefaultConnection('pgsql');
        $this->project = app(TenantContext::class)->run($this->owner->id, $this->tenant, fn () => app(Profiles::class)->create($this->workspace, 'SIMULATED module project', 'writing'));
        $this->dir = sys_get_temp_dir().'/extensions-SIMULATED-'.Str::uuid();
        mkdir($this->dir, 0700);
        $keys = sodium_crypto_sign_keypair();
        $key = sodium_crypto_sign_publickey($keys);
        $g = ['schema_version' => 2, 'product' => 'official-module', 'module_id' => 'official.fixture', 'installation_id' => 'SIMULATED-installation', 'versions' => ['1.0.0'], 'not_before' => time() - 10, 'expires_at' => time() + 3600, 'revoked' => false, 'scope' => ['tenant_ids' => [$this->tenant], 'workspace_ids' => [$this->workspace], 'project_ids' => [$this->project]]];
        $raw = Scope::json($g);
        $this->envelope = Scope::json(['payload' => base64_encode($raw), 'signature' => base64_encode(sodium_crypto_sign_detached($raw, sodium_crypto_sign_secretkey($keys)))]);
        config(['ai.installation_id' => 'SIMULATED-installation', 'official_modules.issuer_key' => base64_encode($key), 'official_modules.issuer_sha256' => hash('sha256', $key), 'official_modules.rights_directory' => $this->dir, 'official_modules.compiled' => ['official.fixture' => ['id' => 'official.fixture', 'version' => '1.0.0', 'commercial' => true, 'category' => 'administration', 'requires_core' => false]]]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function endpoint(): string
    {
        return '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/projects/'.$this->project.'/extensions/rights';
    }

    public function test_actual_signed_import_activation_and_private_history_do_not_issue_core(): void
    {
        $this->postJson($this->endpoint(), ['envelope' => $this->envelope, 'product' => 'official.fixture', 'version' => '1.0.0'])->assertOk()->assertJsonPath('imported', true);
        $active = $this->dir.'/'.hash('sha256', 'official.fixture').'.json';
        $this->assertSame($this->envelope, file_get_contents($active));
        $this->assertSame(0600, fileperms($active) & 0777);
        $this->assertCount(2, glob($this->dir.'/history/*'));
        $this->assertSame(0, DB::table('ai_core_entitlements')->count());
        $m = app(OfficialModules::class);
        $m->install('official.fixture');
        $revision = DB::table('official_module_states')->where('id', 'official.fixture')->value('revision');
        app(TenantContext::class)->run($this->owner->id, $this->tenant, function () use ($m, $revision) {
            $m->activate('official.fixture', $revision, $this->workspace, $this->project);
            $m->assertActive('official.fixture', $this->workspace, $this->project);
            $view = app(ExtensionsCenter::class)->listing($this->workspace, $this->project);
            $product = collect($view['products'])->firstWhere('id', 'official.fixture');
            $this->assertTrue($product['entitled']);
            $this->assertSame('administration', $product['category']);
            $this->assertFalse($product['requires_core']);
        });
        Http::assertNothingSent();
    }

    public function test_preview_prices_include_commercial_connectors_and_core_without_creating_offers(): void
    {
        $products = collect(app(ExtensionsCenter::class)->listing()['products'])->keyBy('id');
        foreach ([
            'official.connector.notion' => 6900,
            'official.connector.slack' => 6900,
            'official.meeting-intelligence' => 6900,
            'core.basic' => 99900,
            'core.plus' => 299900,
        ] as $product => $amount) {
            $this->assertSame(['amount' => $amount, 'currency' => 'USD', 'months' => 12], $products[$product]['preview_price']);
            $this->assertSame([], $products[$product]['offers']);
        }
        foreach (['connector.google_drive', 'connector.github'] as $product) {
            $this->assertTrue($products[$product]['included']);
            $this->assertNull($products[$product]['preview_price']);
        }
        $this->assertSame(['amount' => 11900, 'currency' => 'USD', 'months' => null], $products['official.billing']['preview_price']);
        $this->assertSame([], $products['official.billing']['offers']);
        Http::assertNothingSent();
    }

    public function test_billing_card_projects_an_authorized_official_offer_for_an_operator_with_recent_authentication(): void
    {
        $offer = [
            'product_id' => 'official.billing',
            'checkout_url' => '/official-store/offers/'.(string) Str::uuid(),
            'amount' => 59500, 'currency' => 'BRL', 'months' => null,
        ];
        $this->mock(OfficialProductOffers::class, function ($catalog) use ($offer) {
            $catalog->shouldReceive('published')->andReturn([[...$offer, 'amount' => 11900, 'currency' => 'USD'], $offer]);
            $catalog->shouldReceive('purchases')->once()->andReturn([]);
            $catalog->shouldReceive('sandboxOffers')->andReturn([]);
        });

        $billing = fn () => collect(app(ExtensionsCenter::class)->listing()['products'])->firstWhere('id', 'official.billing');
        $this->assertSame([$offer], $billing()['offers']);

        $this->withSession(['auth.password_confirmed_at' => 0]);
        $this->assertSame([], $billing()['offers']);
        Http::assertNothingSent();
    }

    public function test_optional_catalog_does_not_require_commerce_code_or_publish_checkout(): void
    {
        config(['official_modules.compiled' => []]);

        $products = collect(app(ExtensionsCenter::class)->listing()['products'])->keyBy('id');
        foreach ([
            'official.skills' => ['1.0.0', 6900],
            'official.connector.google_calendar' => ['0.1.0', 3900],
            'official.whatsapp' => ['0.1.0', null],
            'official.vertical-crm' => ['0.1.0', null],
        ] as $id => [$version, $amount]) {
            $product = $products[$id];
            $this->assertSame($version, $product['catalog_version']);
            $this->assertNull($product['version']);
            $this->assertFalse($product['planned']);
            $this->assertFalse($product['included']);
            $this->assertFalse($product['code_available']);
            $this->assertFalse($product['active']);
            $this->assertFalse($product['requires_core']);
            $this->assertSame([], $product['offers']);
            $this->assertSame([], $product['sandbox_offer_links']);
            $this->assertSame($amount === null ? null : ['amount' => $amount, 'currency' => 'USD', 'months' => null], $product['preview_price']);
        }
        Http::assertNothingSent();
    }

    public function test_community_discovers_only_current_offers_for_its_installation(): void
    {
        $installation = (string) Str::uuid();
        $offer = (string) Str::uuid();
        $connectorOffer = (string) Str::uuid();
        $keys = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($keys);
        $path = $this->dir.'/delivery.key';
        file_put_contents($path, base64_encode(sodium_crypto_sign_secretkey($keys)));
        chmod($path, 0600);
        config([
            'ai.installation_id' => $installation,
            'official_modules.compiled' => [],
            'official_modules.commerce_origin' => 'https://store.example.test',
            'official_modules.commerce_catalog_mode' => 'sandbox',
            'official_modules.delivery_key_file' => $path,
            'official_modules.billing_sandbox_offer' => (string) Str::uuid(),
        ]);
        Route::post('/settings/extensions/commerce-enrollment', fn () => abort(503))->name('community-commerce.enrollment');
        Route::getRoutes()->refreshNameLookups();
        $row = ['offer_id' => $offer, 'product_id' => 'official.billing', 'amount' => 11900,
            'currency' => 'USD', 'cadence' => 'one_time', 'expires_at' => now()->timestamp + 60];
        $academy = ['product_id' => 'official.academy', ...ProductCatalog::ACADEMY_EXTENSION];
        $body = ['schema' => 'aiblue.community-offers.v1', 'installation' => $installation,
            'mode' => 'sandbox', 'products' => [$academy], 'offers' => [
                [...$row, 'url' => 'https://elsewhere.example.test/collect'],
                [...$row, 'offer_id' => $connectorOffer, 'product_id' => 'official.connector.google_calendar', 'amount' => 3900],
                [...$row, 'product_id' => 'official.meeting-intelligence', 'expires_at' => now()->timestamp - 1],
                [...$row, 'product_id' => 'official.skills'],
                [...$row, 'product_id' => 'official.skills', 'offer_id' => (string) Str::uuid()],
                [...$row, 'product_id' => 'connector.github'],
            ]];
        $replies = [
            Http::response($body),
            Http::response([...$body, 'installation' => (string) Str::uuid()]),
            Http::response([...$body, 'mode' => 'live']),
            Http::response(null, 403),
            Http::response(null, 302, ['Location' => 'https://elsewhere.example.test/collect']),
            Http::response([...$body, 'products' => [$academy, $academy]]),
            Http::response([...$body, 'products' => [[...$academy, 'checkout_url' => 'https://elsewhere.example.test/collect']]]),
        ];
        $nonces = [];
        Http::fake(function ($request) use ($installation, $public, &$replies, &$nonces) {
            $this->assertSame('GET', $request->method());
            $this->assertSame('https://store.example.test/official-store/catalog/v1?installation='.$installation, $request->url());
            $time = $request->header('X-AiBlue-Time')[0];
            $nonce = $request->header('X-AiBlue-Nonce')[0];
            $this->assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $nonce);
            $this->assertNotContains($nonce, $nonces);
            $nonces[] = $nonce;
            $message = implode("\n", ['aiblue-community-catalog-v1', 'GET', '/official-store/catalog/v1', $installation, $time, $nonce]);
            $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($request->header('X-AiBlue-Signature')[0], true), $message, $public));

            return array_shift($replies);
        });

        $listing = fn () => app(ExtensionsCenter::class)->listing();
        $products = fn () => collect($listing()['products'])->keyBy('id');
        $current = $products();
        $this->assertSame([
            'url' => 'https://store.example.test/official-store/offers/'.$offer.'?installation='.$installation,
            'mode' => 'sandbox', 'amount' => 11900, 'currency' => 'USD', 'months' => null,
        ], $current['official.billing']['external_offer']);
        $this->assertFalse($current['official.billing']['code_available']);
        $this->assertSame('https://store.example.test/official-store/offers/'.$connectorOffer.'?installation='.$installation,
            $current['official.connector.google_calendar']['external_offer']['url']);
        $this->assertArrayNotHasKey('external_offer', $current['official.meeting-intelligence']);
        $this->assertArrayNotHasKey('external_offer', $current['official.skills']);
        $this->assertArrayNotHasKey('external_offer', $current['connector.github']);
        $academyProduct = $current['official.academy'];
        $this->assertTrue($academyProduct['official_catalog_listed']);
        $this->assertSame('learning', $academyProduct['category']);
        $this->assertSame('0.1.0', $academyProduct['catalog_version']);
        $this->assertFalse($academyProduct['code_available']);
        $this->assertFalse($academyProduct['registered']);
        $this->assertFalse($academyProduct['active']);
        $this->assertSame([], $academyProduct['offers']);
        $this->assertArrayNotHasKey('external_offer', $academyProduct);
        for ($i = 0; $i < 4; $i++) {
            $catalog = $listing();
            $billing = collect($catalog['products'])->firstWhere('id', 'official.billing');
            $this->assertArrayNotHasKey('external_offer', $billing);
            $this->assertArrayNotHasKey('external_sandbox_offer', $billing);
            $this->assertSame($i === 2 ? '/settings/extensions/commerce-enrollment' : null, $catalog['commerceEnrollmentUrl']);
            $this->assertArrayNotHasKey('official_catalog_listed', collect($catalog['products'])->firstWhere('id', 'official.academy'));
        }
        for ($i = 0; $i < 2; $i++) {
            $current = $products();
            $this->assertSame('learning', $current['official.academy']['category']);
            $this->assertArrayNotHasKey('official_catalog_listed', $current['official.academy']);
            $this->assertArrayHasKey('external_offer', $current['official.billing']);
        }
        chmod($path, 0644);
        $this->assertArrayNotHasKey('external_offer', $products()['official.billing']);
        config(['official_modules.commerce_catalog_mode' => null]);
        $this->assertSame('/settings/extensions/commerce-enrollment', $listing()['commerceEnrollmentUrl']);
        $this->assertSame('/extensions?view=access', $listing()['beneficiaryGrantsUrl']);
        $this->get('/extensions?view=access')->assertOk()->assertInertia(fn ($page) => $page
            ->component('extensions/index')->where('extensionCenter.view', 'access'));
        $scoped = app(TenantContext::class)->run($this->owner->id, $this->tenant,
            fn () => app(ExtensionsCenter::class)->listing($this->workspace, $this->project));
        $this->assertSame('/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/extensions/access', $scoped['beneficiaryGrantsUrl']);
        $legacy = $products()['official.billing'];
        $this->assertArrayNotHasKey('external_sandbox_offer', $legacy);
        $this->assertArrayNotHasKey('external_offer', $legacy);
        $this->actingAs(User::factory()->create())->get('/extensions')->assertForbidden();
        Http::assertSentCount(7);
    }

    public function test_community_displays_a_verified_billing_right_without_claiming_code_or_activation(): void
    {
        $keys = sodium_crypto_sign_keypair();
        $key = sodium_crypto_sign_publickey($keys);
        $version = ModuleMetadata::BILLING_VERSION;
        $payload = Scope::json([
            'schema_version' => 2,
            'product' => 'official-module',
            'module_id' => 'official.billing',
            'installation_id' => 'SIMULATED-installation',
            'versions' => [$version],
            'not_before' => time() - 10,
            'expires_at' => time() + 3600,
            'revoked' => false,
            'scope' => ['tenant_ids' => [], 'workspace_ids' => [], 'project_ids' => []],
            'grant_id' => (string) Str::uuid(),
        ]);
        $proof = Scope::json(['payload' => base64_encode($payload), 'signature' => base64_encode(sodium_crypto_sign_detached($payload, sodium_crypto_sign_secretkey($keys)))]);
        config(['official_modules.compiled' => [], 'official_modules.issuer_key' => base64_encode($key), 'official_modules.issuer_sha256' => hash('sha256', $key)]);
        $this->postJson($this->endpoint(), ['envelope' => $proof, 'product' => 'official.billing', 'version' => $version])->assertOk()->assertJsonPath('imported', true);

        $product = collect(app(ExtensionsCenter::class)->listing()['products'])->firstWhere('id', 'official.billing');
        $this->assertTrue($product['entitled']);
        $this->assertFalse($product['code_available']);
        $this->assertFalse($product['active']);
        $this->assertFalse($product['requires_core']);
        $this->assertSame([], $product['offers']);
        $this->assertSame(0, DB::table('official_module_states')->where('id', 'official.billing')->count());
        $this->assertSame(0, DB::table('ai_core_entitlements')->count());
        Http::assertNothingSent();
    }

    public function test_unprivileged_foreign_installation_and_modified_proofs_cannot_import(): void
    {
        $body = ['envelope' => $this->envelope, 'product' => 'official.fixture', 'version' => '1.0.0'];
        config(['ai.installation_id' => 'SIMULATED-foreign']);
        $this->postJson($this->endpoint(), $body)->assertForbidden();
        config(['ai.installation_id' => 'SIMULATED-installation']);
        $e = Scope::decode($this->envelope);
        $e['payload'] = base64_encode('{}');
        $this->postJson($this->endpoint(), [...$body, 'envelope' => Scope::json($e)])->assertForbidden();
        foreach (['not-json', 'null', '{"payload":[],"signature":[]}'] as $malformed) {
            $this->postJson($this->endpoint(), [...$body, 'envelope' => $malformed])->assertForbidden();
        }
        $this->actingAs(User::factory()->create());
        $this->postJson($this->endpoint(), $body)->assertForbidden();
        $this->assertFileDoesNotExist($this->dir.'/'.hash('sha256', 'official.fixture').'.json');
        Http::assertNothingSent();
    }

    public function test_grouped_views_are_validated_without_relaxing_installation_authority(): void
    {
        config(['inertia.ssr.enabled' => false]);
        $this->get('/extensions')->assertOk()->assertInertia(fn ($page) => $page->where('extensionCenter.view', 'discover'));
        foreach (['discover', 'owned', 'access'] as $view) {
            $this->get('/extensions?view='.$view)->assertOk()->assertInertia(fn ($page) => $page->where('extensionCenter.view', $view));
        }
        $this->getJson('/extensions?view=inventory')->assertUnprocessable()->assertJsonValidationErrors('view');
        $this->actingAs(User::factory()->create(['two_factor_confirmed_at' => now()]));
        foreach (['discover', 'owned', 'access'] as $view) {
            $this->get('/extensions?view='.$view)->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_registered_version_is_not_inferred_from_available_or_catalog_code(): void
    {
        config(['inertia.ssr.enabled' => false]);
        $product = fn () => collect(app(ExtensionsCenter::class)->listing()['products'])->firstWhere('id', 'official.fixture');
        $this->assertNull($product()['installed_version']);
        app(OfficialModules::class)->install('official.fixture');
        // Module IDs contain dots; replace the compiled map instead of interpreting the ID as a config path.
        $compiled = config('official_modules.compiled', []);
        $compiled['official.fixture']['version'] = '2.0.0';
        config(['official_modules.compiled' => $compiled]);
        $this->assertSame('2.0.0', config('official_modules.compiled')['official.fixture']['version']);
        $this->assertSame('1.0.0', $product()['installed_version']);
        $this->assertSame('2.0.0', $product()['version']);
        $this->assertFalse($product()['active']);
        $this->withSession(['auth.password_confirmed_at' => 0]);
        $this->assertFalse($product()['activation_known']);
        $this->assertNull($product()['installed_version']);
        $this->assertSame('1.0.0', DB::table('official_module_states')->where('id', 'official.fixture')->value('version'));
        Http::assertNothingSent();
    }

    public function test_grouped_workspace_access_remains_available_to_nonoperator_admin_without_global_inventory(): void
    {
        config(['inertia.ssr.enabled' => false]);
        $admin = User::factory()->create(['two_factor_confirmed_at' => now()]);
        DB::connection('migrator')->table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $admin->id, 'role' => 'admin']);
        DB::connection('migrator')->table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $admin->id]);
        $this->actingAs($admin);
        $path = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/extensions/access';
        $this->get($path)->assertOk()->assertInertia(fn ($page) => $page->component('extensions/access')->where('workspace.id', $this->workspace)->missing('extensionCenter')->where('installationExtensions', null));
        $this->get('/extensions?view=access')->assertForbidden();
        $foreignTenant = (string) Str::uuid();
        $foreignWorkspace = (string) Str::uuid();
        DB::connection('migrator')->table('tenants')->insert(['id' => $foreignTenant, 'name' => 'SIMULATED unrelated tenant']);
        DB::connection('migrator')->table('workspaces')->insert(['id' => $foreignWorkspace, 'tenant_id' => $foreignTenant, 'name' => 'SIMULATED unrelated workspace']);
        $this->get('/tenants/'.$foreignTenant.'/workspaces/'.$foreignWorkspace.'/extensions/access')->assertForbidden();
        Http::assertNothingSent();
    }
}
