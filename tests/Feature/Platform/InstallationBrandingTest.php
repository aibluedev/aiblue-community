<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\Installation\BrandingSettings;
use App\Platform\Localization\CatalogRegistry;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class InstallationBrandingTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]))->withSession(['auth.password_confirmed_at' => time()]);
        DB::setDefaultConnection('pgsql');
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    /** @return array<string,mixed> */
    private function data(): array
    {
        return ['version' => DB::table('installation_settings')->where('id', 1)->value('version'), 'name' => 'SIMULATED & Company', 'description' => 'Public identity only', 'primary' => '#ffff00', 'accent' => '#ffdddd', 'public_assets_confirmed' => true];
    }

    private function png(int $width = 16, int $height = 16): string
    {
        $chunk = fn ($type, $bytes) => pack('N', strlen($bytes)).$type.$bytes.pack('N', crc32($type.$bytes));

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', gzcompress(str_repeat("\0".str_repeat("\x20\x40\x60", $width), $height))).$chunk('IEND', '');
    }

    private function coverData(string $action = 'replace'): array
    {
        return ['version' => DB::table('installation_settings')->value('version'), 'action' => $action, ...($action === 'replace' ? ['public_assets_confirmed' => true] : [])];
    }

    public function test_onboarding_cover_default_is_the_exact_local_asset_and_has_only_public_metadata(): void
    {
        $cover = app(BrandingSettings::class)->public()['onboarding_cover'];
        $this->assertSame(['url', 'digest', 'mime'], array_keys($cover));
        $this->assertSame('/images/onboarding-cover.webp', $cover['url']);
        $this->assertSame('6c51ced7cecf1f8e10c9f86f40f27e13e83b696549862f48b1cb77a8abcdcfb1', hash_file('sha256', public_path('images/onboarding-cover.webp')));
        $this->assertSame(29598, filesize(public_path('images/onboarding-cover.webp')));
        $this->assertSame([1672, 941], array_slice(getimagesize(public_path('images/onboarding-cover.webp')), 0, 2));
        $this->assertFalse(app(BrandingSettings::class)->configuration()['onboarding_cover_customized']);
        auth()->logout();
        $this->get('/login')->assertOk()->assertDontSee('installation-branding/');
        Http::assertNothingSent();
    }

    public function test_onboarding_cover_replace_remove_and_default_preserve_all_other_branding_and_historical_bytes(): void
    {
        $logo = $this->png();
        $this->post('/operator/installation/branding', [...$this->data(), 'logo' => UploadedFile::fake()->createWithContent('logo.png', $logo), 'favicon' => UploadedFile::fake()->createWithContent('favicon.png', $logo)])->assertRedirect();
        $before = json_decode(DB::table('installation_settings')->value('branding'), true);
        $cover = $this->png(20, 20);
        $this->post('/operator/installation/branding/cover', [...$this->coverData(), 'onboarding_cover' => UploadedFile::fake()->createWithContent('cover.png', $cover)])->assertRedirect('/operator/installation');
        $public = (new BrandingSettings)->public()['onboarding_cover'];
        $this->assertSame('/branding/onboarding-cover/'.hash('sha256', $cover), $public['url']);
        $this->assertTrue((new BrandingSettings)->configuration()['onboarding_cover_customized']);
        $this->get($public['url'])->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff')->assertContent($cover);
        $this->assertSame($before, array_diff_key(json_decode(DB::table('installation_settings')->value('branding'), true), ['onboarding_cover' => true]));
        // Ordinary identity edits must not discard the independent cover setting.
        $this->post('/operator/installation/branding', $this->data())->assertRedirect();
        $this->assertSame($public, (new BrandingSettings)->public()['onboarding_cover']);
        $this->post('/operator/installation/branding/cover', $this->coverData('default'))->assertRedirect();
        $this->assertSame('/images/onboarding-cover.webp', (new BrandingSettings)->public()['onboarding_cover']['url']);
        $this->assertSame($before, json_decode(DB::table('installation_settings')->value('branding'), true));
        $this->get($public['url'])->assertNotFound();
        Storage::disk('local')->assertExists('installation-branding/'.hash('sha256', $cover).'.img');
        $this->post('/operator/installation/branding/cover', [...$this->coverData(), 'onboarding_cover' => UploadedFile::fake()->createWithContent('cover.png', $cover)])->assertRedirect();
        $this->post('/operator/installation/branding/cover', $this->coverData('remove'))->assertRedirect();
        $this->assertSame($before, json_decode(DB::table('installation_settings')->value('branding'), true));
        $this->assertSame('USD', DB::table('installation_settings')->value('default_currency'));
        Http::assertNothingSent();
    }

    public function test_onboarding_cover_cas_conflicts_and_invalid_uploads_do_not_mutate_settings(): void
    {
        $data = $this->coverData();
        foreach ([['fake.webp', '<svg><script/></svg>'], ['huge.png', str_repeat('x', 524289)], ['wide.png', $this->png(2049, 1)], ['pixels.png', $this->png(1500, 1500)]] as [$name, $bytes]) {
            $this->postJson('/operator/installation/branding/cover', [...$data, 'onboarding_cover' => UploadedFile::fake()->createWithContent($name, $bytes)])->assertUnprocessable()->assertJsonValidationErrors('onboarding_cover');
            $this->assertNull(DB::table('installation_settings')->value('branding'));
        }
        $this->postJson('/operator/installation/branding/cover', [...$data, 'onboarding_cover' => ['not a file']])->assertUnprocessable();
        $this->postJson('/operator/installation/branding/cover', [...$data, 'public_assets_confirmed' => false, 'onboarding_cover' => UploadedFile::fake()->createWithContent('cover.png', $this->png())])->assertUnprocessable()->assertJsonValidationErrors('public_assets_confirmed');
        $this->postJson('/operator/installation/branding/cover', [...$data, 'onboarding_cover' => UploadedFile::fake()->createWithContent('cover.png', $this->png())])->assertRedirect();
        $record = DB::table('installation_settings')->first();
        $this->postJson('/operator/installation/branding/cover', ['version' => $data['version'], 'action' => 'remove'])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertEquals($record, DB::table('installation_settings')->first());
        Http::assertNothingSent();
    }

    public function test_onboarding_cover_missing_or_corrupt_custom_bytes_never_block_login_or_expose_storage_paths(): void
    {
        $png = $this->png();
        $this->post('/operator/installation/branding/cover', [...$this->coverData(), 'onboarding_cover' => UploadedFile::fake()->createWithContent('cover.png', $png)])->assertRedirect();
        $public = (new BrandingSettings)->public()['onboarding_cover'];
        $path = 'installation-branding/'.hash('sha256', $png).'.img';
        Storage::disk('local')->put($path, 'corrupt');
        auth()->logout();
        $this->get($public['url'])->assertNotFound();
        $this->get('/login')->assertOk()->assertDontSee('installation-branding/');
        Storage::disk('local')->delete($path);
        $this->get($public['url'])->assertNotFound();
        $this->get('/login')->assertOk();
        Http::assertNothingSent();
    }

    public function test_onboarding_cover_change_requires_operator_mfa_and_recent_auth_in_routes_and_service(): void
    {
        $this->actingAs(User::factory()->create());
        $this->postJson('/operator/installation/branding/cover', $this->coverData('remove'))->assertForbidden();
        try {
            app(BrandingSettings::class)->saveCover($this->coverData('remove'), null);
            $this->fail('Cover service bypassed operator authorization');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]))->withSession(['auth.password_confirmed_at' => 0]);
        $this->post('/operator/installation/branding/cover', $this->coverData('remove'))->assertRedirect('/user/confirm-password');
        $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => null]))->withSession(['auth.password_confirmed_at' => time()]);
        $this->post('/operator/installation/branding/cover', $this->coverData('remove'))->assertRedirect('/settings/security');
        $this->assertNull(DB::table('installation_settings')->value('branding'));
        Http::assertNothingSent();
    }

    public function test_onboarding_cover_locale_keys_and_pack_integrity_use_the_existing_catalog_contract(): void
    {
        $registry = app(CatalogRegistry::class);
        foreach (['en' => 'Onboarding cover', 'pt_BR' => 'Capa de boas-vindas', 'es' => 'Portada de bienvenida'] as $locale => $title) {
            $pack = $registry->base($locale);
            $this->assertSame($title, $pack['messages']['community']['branding.cover.title']);
            $this->assertSame(hash('sha256', 'Onboarding cover'), $pack['source_hashes']['community']['branding.cover.title']);
        }
    }

    public function test_installation_identity_saves_escapes_metadata_and_serves_only_explicit_public_images_then_resets(): void
    {
        $settings = app(BrandingSettings::class);
        $png = $this->png();
        $old = $settings->public();
        $data = $this->data();
        $this->post('/operator/installation/branding', [...$data, 'logo' => UploadedFile::fake()->createWithContent('logo.png', $png), 'favicon' => UploadedFile::fake()->createWithContent('favicon.png', $png)])->assertRedirect('/operator/installation');
        $brand = $settings->public();
        $this->assertSame($data['name'], $brand['name']);
        $this->assertSame('/branding/logo/'.hash('sha256', $png), $brand['logo_url']);
        $this->assertStringNotContainsString('storage/', json_encode($brand, JSON_THROW_ON_ERROR));
        $this->assertSame('USD', DB::table('installation_settings')->value('default_currency'));
        // Public identity is intentional; private content never becomes a public asset by supplying its digest/path.
        auth()->logout();
        $this->get($brand['logo_url'])->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, private')->assertContent($png);
        Storage::disk('local')->put('tenant/private-secret', 'SIMULATED private document');
        $this->get('/branding/logo/'.hash('sha256', 'SIMULATED private document'))->assertNotFound();
        $this->get('/branding/document/'.hash('sha256', $png))->assertNotFound();
        $html = $this->get('/login')->assertOk();
        $html->assertSee('name="robots" content="noindex,nofollow,noarchive"', false)->assertSee('SIMULATED &amp; Company', false)->assertDontSee('SIMULATED private document')->assertSee('id="installation-brand-tokens"', false);
        $this->actingAs(User::query()->where('is_operator', true)->firstOrFail())->withSession(['auth.password_confirmed_at' => time()]);
        $this->post('/operator/installation/branding/reset', ['version' => DB::table('installation_settings')->value('version')])->assertRedirect('/operator/installation');
        $this->assertSame($old, $settings->public());
        $this->get($brand['logo_url'])->assertNotFound();
        Storage::disk('local')->assertExists('installation-branding/'.hash('sha256', $png).'.img');
        $this->assertSame(2, DB::table('management_events')->whereIn('type', ['installation.branding.updated.v1', 'installation.branding.reset.v1'])->count());
        Http::assertNothingSent();
    }

    public function test_untrusted_fields_stale_version_and_unconfirmed_publication_do_not_mutate_settings(): void
    {
        $data = $this->data();
        foreach (['name' => '<script>bad</script>', 'description' => "bad\ncontrol", 'primary' => 'red;}</style><script>', 'accent' => '#fff', 'public_assets_confirmed' => false] as $key => $value) {
            $this->postJson('/operator/installation/branding', [...$data, $key => $value])->assertUnprocessable()->assertJsonValidationErrors($key);
        }
        $this->assertNull(DB::table('installation_settings')->value('branding'));
        $this->postJson('/operator/installation/branding', $data)->assertRedirect();
        $saved = DB::table('installation_settings')->first();
        $this->postJson('/operator/installation/branding', [...$data, 'name' => 'stale'])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertEquals($saved, DB::table('installation_settings')->first());
    }

    public function test_image_type_dimensions_and_integrity_fail_closed_without_publishing_private_uploads(): void
    {
        foreach ([['logo', 'fake.png', '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>'], ['logo', 'wide.png', $this->png(2049, 1)], ['favicon', 'tiny.png', $this->png(1, 1)], ['favicon', 'rectangle.png', $this->png(16, 32)], ['logo', 'large.png', str_repeat('x', 524289)]] as [$kind, $name, $bytes]) {
            $this->postJson('/operator/installation/branding', [...$this->data(), $kind => UploadedFile::fake()->createWithContent($name, $bytes)])->assertUnprocessable();
            $this->assertNull(DB::table('installation_settings')->value('branding'));
        }
        $this->postJson('/operator/installation/branding', [...$this->data(), 'logo' => ['not a file']])->assertUnprocessable()->assertJsonValidationErrors('logo');
        $png = $this->png();
        app(BrandingSettings::class)->save($this->data(), UploadedFile::fake()->createWithContent('logo.png', $png), null);
        Storage::disk('local')->put('installation-branding/'.hash('sha256', $png).'.img', 'corrupt');
        $this->get('/branding/logo/'.hash('sha256', $png))->assertNotFound();
    }

    public function test_member_cannot_change_installation_even_with_tenant_access_and_services_enforce_privilege(): void
    {
        $data = $this->data();
        $this->actingAs(User::factory()->create());
        $this->get('/operator/installation')->assertForbidden();
        $this->postJson('/operator/installation/branding', $data)->assertForbidden();
        $this->postJson('/operator/installation/branding/reset', ['version' => $data['version']])->assertForbidden();
        foreach (['configuration', 'save', 'reset'] as $method) {
            try {
                $settings = app(BrandingSettings::class);
                match ($method) {
                    'save' => $settings->save($data, null, null), 'reset' => $settings->reset($data['version']), default => $settings->configuration()
                };
                $this->fail('Service bypassed installation authorization');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        $this->assertNull(DB::table('installation_settings')->value('branding'));
    }

    public function test_missing_mfa_recent_auth_and_suspended_operator_are_denied(): void
    {
        $data = $this->data();
        $this->withSession(['auth.password_confirmed_at' => 0])->post('/operator/installation/branding', $data)->assertRedirect('/user/confirm-password');
        $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => null]))->withSession(['auth.password_confirmed_at' => time()])->post('/operator/installation/branding', $data)->assertRedirect('/settings/security');
        $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now(), 'account_status' => 'suspended']))->postJson('/operator/installation/branding', $data)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_malicious_appearance_cookie_cannot_enter_root_script(): void
    {
        auth()->logout();
        $this->withCookie('appearance', "dark';alert('SIMULATED_COOKIE_INJECTION');//")->get('/login')->assertOk()->assertDontSee('SIMULATED_COOKIE_INJECTION')->assertSee('const appearance = "system";', false);
    }
}
