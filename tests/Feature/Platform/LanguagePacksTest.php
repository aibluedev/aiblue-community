<?php

namespace Tests\Feature\Platform;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Platform\Identity\Invitations;
use App\Platform\Localization\CatalogLoader;
use App\Platform\Localization\CatalogRegistry;
use App\Platform\Localization\LanguagePacks;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class LanguagePacksTest extends TestCase
{
    use DatabaseMigrations;

    private User $operator;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->operator = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now(), 'language' => 'pt_BR']);
        $this->member = User::factory()->create(['language' => 'en']);
        DB::setDefaultConnection('pgsql');
        $this->app->forgetScopedInstances();
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => time()]);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function pack(string $locale = 'es'): array
    {
        $p = app(CatalogRegistry::class)->base($locale);
        $key = app(CatalogRegistry::class)->aliases()['community']['Chat'];
        $p['messages']['community'][$key] = 'SIMULATED charla';

        return $p;
    }

    private function version(string $locale): string
    {
        return DB::table('language_packs')->where('locale', $locale)->value('version');
    }

    public function test_once_identity_changes_with_locale_publication_and_extension_revision(): void
    {
        $packs = app(LanguagePacks::class);
        $before = $packs->projectionKey('es');
        $this->assertNotSame($before, $packs->projectionKey('en'));
        $packs->save($this->pack(), null);
        $packs->publish('es', $this->version('es'), true, true);
        $published = $packs->projectionKey('es');
        $this->assertNotSame($before, $published);
        app(CatalogRegistry::class)->register('synthetic', ['hello' => 'Synthetic hello']);
        $this->assertNotSame($published, $packs->projectionKey('es'));
        $headers = ['X-Inertia' => 'true', 'Accept' => 'text/html', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()) ?? ''];
        $first = $this->get('/settings/profile', $headers)->assertOk();
        $this->assertArrayHasKey('localization', $first->json('props'));
        $headers['X-Inertia-Except-Once-Props'] = implode(',', array_keys($first->json('onceProps')));
        $this->assertArrayNotHasKey('localization', $this->get('/settings/profile', $headers)->assertOk()->json('props'));
    }

    public function test_drafts_are_private_and_publication_changes_runtime_without_rebuild_or_user_content(): void
    {
        $packs = app(LanguagePacks::class);
        $key = app(CatalogRegistry::class)->aliases()['community']['Chat'];
        $this->assertInstanceOf(CatalogLoader::class, app('translator')->getLoader());
        $before = $packs->projection('es');
        $this->assertNotSame('es', $before['locale']);
        $packs->save($this->pack(), null);
        $this->assertSame($before['version'], $packs->projection('es')['version']);
        $packs->publish('es', $this->version('es'), true, true);
        $this->assertSame('es', $packs->projection('es')['locale']);
        $this->assertSame('SIMULATED charla', $packs->projection('es')['messages']['community'][$key]);
        $this->assertNotSame($before['version'], $packs->projection('es')['version']);
        $this->assertSame('ltr', $packs->projection('es')['direction']);
        $this->assertSame(0, DB::table('ai_runs')->count());
        $this->assertSame(0, DB::table('ai_core_entitlements')->count());
        Http::assertNothingSent();
    }

    public function test_routes_import_preview_exports_pagination_and_stale_publication_are_authorized(): void
    {
        $missingSources = [];
        for ($index = 1; $index <= 51; $index++) {
            $missingSources['entry_'.$index] = 'SIMULATED missing pagination entry '.$index;
        }
        app(CatalogRegistry::class)->register('synthetic_missing', $missingSources);
        $raw = json_encode($this->pack(), JSON_THROW_ON_ERROR);
        $this->postJson('/operator/languages/preview', ['pack' => UploadedFile::fake()->createWithContent('language.json', $raw)])->assertOk()->assertJsonPath('pack.locale', 'es');
        $this->postJson('/operator/languages/import', ['raw' => $raw, 'expected_version' => null])->assertCreated();
        $version = $this->version('es');
        $this->get('/operator/languages?locale=es&filter=missing')->assertOk()->assertInertia(fn ($p) => $p->where('catalog.locale', 'es')->has('catalog.rows', 50));
        $export = $this->get('/operator/languages/es/export?missing=1')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->getContent();
        $report = app(LanguagePacks::class)->preview($export);
        $this->assertSame(0, $report['report']['translated']);
        $this->post('/operator/languages/es/publish', ['expected_version' => $version, 'enabled' => true, 'reviewed' => true])->assertRedirect();
        $this->post('/operator/languages/es/publish', ['expected_version' => $version, 'enabled' => true, 'reviewed' => true])->assertSessionHasErrors('version');
        $this->assertSame(2, DB::table('language_pack_versions')->where('locale', 'es')->count());
        $this->actingAs($this->member)->getJson('/operator/languages')->assertForbidden();
        $this->getJson('/operator/languages/es/export')->assertForbidden();
        $this->postJson('/operator/languages/import', ['raw' => $raw, 'expected_version' => $version])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_invalid_imports_fallback_cycles_and_namespace_collisions_fail_without_publication(): void
    {
        $p = $this->pack();
        foreach (['{"locale":"en","loc\\u0061le":"ar"}', str_replace('"ltr"', '"invalid"', json_encode($p)), str_replace('"fallback":"en"', '"fallback":"missing"', json_encode($p))] as $raw) {
            $this->postJson('/operator/languages/preview', ['pack' => UploadedFile::fake()->createWithContent('bad.json', $raw)])->assertUnprocessable();
        }
        $p['fallback'] = 'pt_BR';
        app(LanguagePacks::class)->save($p, null);
        app(LanguagePacks::class)->publish('es', $this->version('es'), true, true);
        $pt = app(CatalogRegistry::class)->base('pt_BR');
        $pt['fallback'] = 'es';
        try {
            app(LanguagePacks::class)->preview(json_encode($pt, JSON_THROW_ON_ERROR));
            $this->fail('Cycle accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('language_pack_fallback_cycle', $e->getMessage());
        }
        try {
            app(CatalogRegistry::class)->register('community', ['override' => 'Not allowed']);
            $this->fail('Namespace override accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('language_namespace_invalid_or_registered', $e->getMessage());
        }
        $this->assertSame(1, DB::table('language_packs')->count());
    }

    public function test_missing_entry_import_preserves_overrides_and_obsolete_text_without_publishing(): void
    {
        $packs = app(LanguagePacks::class);
        $registry = app(CatalogRegistry::class);
        $registry->register('synthetic_missing', ['new_entry' => 'SIMULATED new untranslated source']);
        $key = $registry->aliases()['community']['Chat'];
        $p = $this->pack();
        $p['messages']['community']['retired.fixture'] = 'SIMULATED retained old wording';
        $p['source_hashes']['community']['retired.fixture'] = hash('sha256', 'Retired source');
        $packs->save($p, null);
        $packs->publish('es', $this->version('es'), true, true);
        $before = $packs->projection('es')['version'];
        $missing = $packs->export('es', true);
        $newKey = 'new_entry';
        $this->assertSame([$newKey => ''], $missing['messages']['synthetic_missing']);
        $missing['messages']['synthetic_missing'][$newKey] = $registry->sources()['synthetic_missing'][$newKey];
        // A blank template cannot clear a deliberate existing override either.
        $missing['messages']['community'][$key] = '';
        $missing['source_hashes']['community'][$key] = hash('sha256', $registry->sources()['community'][$key]);
        $expected = $this->version('es');
        $this->postJson('/operator/languages/import', ['raw' => json_encode($missing), 'expected_version' => $expected])->assertCreated();
        $draft = $packs->export('es');
        $this->assertSame('SIMULATED charla', $draft['messages']['community'][$key]);
        $this->assertSame('SIMULATED retained old wording', $draft['messages']['community']['retired.fixture']);
        $this->assertSame($registry->sources()['synthetic_missing'][$newKey], $draft['messages']['synthetic_missing'][$newKey]);
        $this->assertSame($before, $packs->projection('es')['version']);
        $this->postJson('/operator/languages/import', ['raw' => json_encode($missing), 'expected_version' => $expected])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertSame(3, DB::table('language_pack_versions')->where('locale', 'es')->count());
        Http::assertNothingSent();
    }

    public function test_complete_history_is_paginated_and_reading_it_never_restores_or_publishes(): void
    {
        $packs = app(LanguagePacks::class);
        $p = $this->pack();
        $first = $packs->save($p, null);
        for ($i = 0; $i < 21; $i++) {
            $packs->save($p, $this->version('es'));
        }
        $before = $this->version('es');
        $latest = $packs->manage('es');
        $older = $packs->manage('es', '', 'all', 1, 2);
        $this->assertCount(20, $latest['versions']);
        $this->assertCount(2, $older['versions']);
        $this->assertSame([2, 1], $older['versions']->pluck('number')->all());
        $this->assertSame(2, $older['history_pages']);
        $this->assertTrue($older['versions']->contains('id', $first));
        $this->assertSame($before, $this->version('es'));
        $this->assertNull(DB::table('language_packs')->where('locale', 'es')->value('published_id'));
        $this->assertSame(22, DB::table('language_pack_versions')->where('locale', 'es')->count());
    }

    public function test_restore_creates_an_independent_draft_and_disable_keeps_stored_preferences_and_history(): void
    {
        $packs = app(LanguagePacks::class);
        // Select this scenario's fallback through the same versioned admin action.
        $packs->setDefault('pt_BR', (string) DB::table('language_preferences')->where('id', 1)->value('version'));
        $this->assertSame('pt_BR', $packs->defaultLocale());
        $key = app(CatalogRegistry::class)->aliases()['community']['Chat'];
        $first = $packs->save($this->pack(), null);
        $packs->publish('es', $this->version('es'), true, true);
        $packs->edit('es', $this->version('es'), [['namespace' => 'community', 'key' => $key, 'value' => 'SIMULATED changed']]);
        $packs->publish('es', $this->version('es'), true, true);
        $packs->restore('es', $first, $this->version('es'));
        $this->assertSame('SIMULATED changed', $packs->projection('es')['messages']['community'][$key]);
        $packs->publish('es', $this->version('es'), true, true);
        $this->assertSame('SIMULATED charla', $packs->projection('es')['messages']['community'][$key]);
        DB::table('users')->where('id', $this->member->id)->update(['language' => 'es']);
        $this->assertSame('es', $this->member->fresh()->preferredLocale());
        $packs->publish('es', $this->version('es'), false, true);
        $this->assertSame('es', $this->member->fresh()->language);
        $this->assertSame('pt_BR', $this->member->fresh()->preferredLocale());
        $this->assertSame(7, DB::table('language_pack_versions')->where('locale', 'es')->count());
    }

    public function test_source_upgrade_and_disabled_extension_preserve_overrides_but_flag_changed_variables(): void
    {
        $registry = app(CatalogRegistry::class);
        $registry->register('synthetic', ['welcome' => 'Hello :name'], ['Welcome fixture' => 'welcome']);
        $p = $this->pack();
        $p['messages']['synthetic'] = ['welcome' => 'SIMULATED Hola :name'];
        $p['source_hashes']['synthetic'] = ['welcome' => hash('sha256', 'Hello :name')];
        $packs = app(LanguagePacks::class);
        $packs->save($p, null);
        $packs->publish('es', $this->version('es'), true, true);
        $next = new CatalogRegistry;
        $next->register('synthetic', ['welcome' => 'Welcome :name on :date'], ['Welcome fixture' => 'welcome']);
        $this->app->instance(CatalogRegistry::class, $next);
        $this->app->forgetInstance(LanguagePacks::class);
        $packs = app(LanguagePacks::class);
        $this->assertSame('Welcome :name on :date', $packs->projection('es')['messages']['synthetic']['welcome']);
        $this->assertSame(1, $packs->manage('es', 'synthetic', 'review')['report']['invalid']);
        $this->assertSame('SIMULATED Hola :name', $packs->manage('es', 'synthetic', 'review')['rows'][0]['value']);
        $this->app->instance(CatalogRegistry::class, new CatalogRegistry);
        $this->app->forgetInstance(LanguagePacks::class);
        $this->assertArrayNotHasKey('synthetic', app(LanguagePacks::class)->projection('es')['messages']);
        $this->assertSame(1, app(LanguagePacks::class)->manage('es')['report']['obsolete']);
        $packs = app(LanguagePacks::class);
        $roundTrip = $packs->export('es');
        $packs->importDraft(json_encode($roundTrip, JSON_THROW_ON_ERROR), $this->version('es'));
        $packs->publish('es', $this->version('es'), true, true);
        $this->assertSame('SIMULATED Hola :name', $packs->export('es')['messages']['synthetic']['welcome']);
        $this->assertArrayNotHasKey('synthetic', $packs->projection('es')['messages']);
        $roundTrip['messages']['synthetic']['welcome'] = 'Not an authorized namespace :name';
        try {
            $packs->preview(json_encode($roundTrip, JSON_THROW_ON_ERROR));
            $this->fail('Disabled extension translation changed through import');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('language_pack_namespace', $e->getMessage());
        }
    }

    public function test_locale_state_is_request_scoped_and_arabic_direction_requires_explicit_activation(): void
    {
        $packs = app(LanguagePacks::class);
        $ar = app(CatalogRegistry::class)->base('ar');
        $packs->save($ar, null);
        $packs->publish('ar', $this->version('ar'), true, true);
        $before = app()->getLocale();
        $this->post('/locale', ['locale' => 'ar', 'return_to' => '/settings/profile'])->assertRedirect();
        $this->get('/login')->assertRedirect(); // Authenticated users keep normal login policy.
        $this->get('/settings/profile')->assertOk()->assertSee('dir="rtl"', false)->assertInertia(fn ($p) => $p->where('locale', 'ar')->where('localization.direction', 'rtl'));
        $this->assertSame($before, app()->getLocale());
        $this->post('/locale', ['locale' => 'en', 'return_to' => '/settings/profile'])->assertRedirect();
        $this->get('/settings/profile')->assertOk()->assertSee('dir="ltr"', false)->assertInertia(fn ($p) => $p->where('locale', 'en'));
        $this->assertSame($before, app()->getLocale());
        $this->post('/locale', ['locale' => 'fr', 'return_to' => '/settings/profile'])->assertSessionHasErrors('locale');
        $this->post('/locale', ['locale' => 'en', 'return_to' => '//untrusted.invalid'])->assertSessionHasErrors('return_to');
    }

    public function test_language_preference_is_private_durable_and_keeps_catalog_selection_and_authority(): void
    {
        $before = $this->operator->fresh()->management_version;
        $this->member->forceFill(['language' => 'pt_BR'])->save();
        $this->post('/locale', ['locale' => 'en', 'catalog_locale' => 'ar', 'return_to' => '/operator/languages', 'user_id' => $this->member->id])
            ->assertRedirect('/operator/languages?catalog_locale=ar');
        $this->assertSame('en', $this->operator->fresh()->language);
        $this->assertSame($before, $this->operator->fresh()->management_version);
        $this->assertSame('pt_BR', $this->member->fresh()->language);
        $this->get('/operator/languages?catalog_locale=ar')->assertOk()->assertInertia(fn ($p) => $p->where('catalog.locale', 'ar')->where('locale', 'en'));
        $this->withSession(['locale' => 'pt_BR'])->get('/settings/profile')->assertOk()->assertInertia(fn ($p) => $p->where('locale', 'en'));
        $this->assertSame('en', $this->operator->fresh()->preferredLocale());
        $this->post('/locale', ['locale' => 'en', 'catalog_locale' => '../../en', 'return_to' => '/operator/languages'])->assertSessionHasErrors('catalog_locale');
        $this->assertTrue($this->operator->fresh()->is_operator);
        Http::assertNothingSent();
    }

    public function test_recipient_notification_locale_and_consecutive_worker_sends_do_not_leak_language(): void
    {
        $packs = app(LanguagePacks::class);
        // New recipients use this installation's explicitly chosen Portuguese default.
        $packs->setDefault('pt_BR', (string) DB::table('language_preferences')->where('id', 1)->value('version'));
        $p = app(CatalogRegistry::class)->base('ar');
        $key = app(CatalogRegistry::class)->aliases()['community']['Workspace invitation'];
        $p['messages']['community'][$key] = 'SIMULATED دعوة';
        $p['source_hashes']['community'][$key] = hash('sha256', 'Workspace invitation');
        $packs->save($p, null);
        $packs->publish('ar', $this->version('ar'), true, true);
        $ar = User::factory()->create(['language' => 'ar']);
        $en = User::factory()->create(['language' => 'en']);
        $subjects = [];
        config(['mail.default' => 'array']);
        Event::listen(MessageSending::class, function ($event) use (&$subjects) {
            $subjects[] = $event->message->getSubject();
        });
        $before = app()->getLocale();
        app(Invitations::class)->deliver($ar->email, str_repeat('a', 64));
        $this->assertStringContainsString('SIMULATED دعوة', $subjects[0]);
        $this->assertSame($before, app()->getLocale());
        $this->app->forgetScopedInstances();
        app(Invitations::class)->deliver($en->email, str_repeat('b', 64));
        $this->assertStringContainsString('Workspace invitation', $subjects[1]);
        $this->assertStringNotContainsString('SIMULATED', $subjects[1]);
        $this->assertSame($before, app()->getLocale());
        app(Invitations::class)->deliver('new-invitee@example.test', str_repeat('c', 64));
        $this->assertStringContainsString('Convite para workspace', $subjects[2]);
        $this->assertSame($before, app()->getLocale());
        Http::assertNothingSent();
    }

    public function test_concurrent_stale_draft_writes_do_not_overwrite_each_other(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required to test actual simultaneous configuration writes.');
        }
        $packs = app(LanguagePacks::class);
        $p = $this->pack();
        $packs->save($p, null);
        $expected = $this->version('es');
        DB::disconnect('pgsql');
        DB::disconnect('migrator');
        $pids = [];
        for ($i = 0; $i < 2; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge('pgsql');
                try {
                    app(LanguagePacks::class)->save($p, $expected);
                    exit(0);
                } catch (HttpExceptionInterface $e) {
                    exit($e->getStatusCode() === 409 ? 3 : 5);
                } catch (\Throwable) {
                    exit(7);
                }
            }
            $this->assertGreaterThan(0, $pid);
            $pids[] = $pid;
        }
        $codes = [];
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            $codes[] = pcntl_wexitstatus($status);
        }
        DB::purge('pgsql');
        DB::purge('migrator');
        sort($codes);
        $this->assertSame([0, 3], $codes);
        $this->assertSame([1, 2], DB::table('language_pack_versions')->where('locale', 'es')->orderBy('number')->pluck('number')->all());
        $this->assertSame(2, DB::table('language_pack_versions')->where('locale', 'es')->count());
    }
}
