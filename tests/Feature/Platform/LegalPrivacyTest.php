<?php

namespace Tests\Feature\Platform;

use App\Contracts\TrackingConsent;
use App\Models\User;
use App\Platform\Identity\RegistrationPolicy;
use App\Platform\Privacy\LegalDocuments;
use App\Platform\Privacy\PrivacyPreferences;
use App\Platform\Privacy\TermsAcceptance;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class LegalPrivacyTest extends TestCase
{
    use DatabaseMigrations;

    private User $operator;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Notification::fake();
        $this->operator = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now(), 'language' => 'en']);
        $this->member = User::factory()->create(['language' => 'en']);
        DB::setDefaultConnection('pgsql');
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => time()]);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function draft(string $kind = 'terms', string $locale = 'en', array $changes = []): string
    {
        $version = DB::table('legal_documents')->where('kind', $kind)->where('locale', $locale)->value('version');

        return app(LegalDocuments::class)->save($kind, $locale, [...['version' => $version, 'title' => 'SIMULATED '.$kind, 'content' => '# SIMULATED legal text only'."\n\n".'No real agreement or promises.', 'change_summary' => 'SIMULATED revision', 'effective_at' => now()->subMinute()->toIso8601String(), 'source_revision' => null], ...$changes]);
    }

    private function publish(string $kind = 'terms', string $locale = 'en', array $changes = []): string
    {
        return app(LegalDocuments::class)->publish($kind, $locale, $this->draft($kind, $locale, $changes));
    }

    private function configure(array $changes = []): void
    {
        $s = app(PrivacyPreferences::class)->settings();
        app(PrivacyPreferences::class)->configure([...['version' => $s->version, 'banner_enabled' => true, 'purposes' => ['affiliates'], 'require_terms' => false, 'reaccept_existing' => false, 'retention_days' => 180], ...$changes]);
    }

    private function expiredChoice(): void
    {
        DB::table('privacy_choices')->insert(['id' => (string) Str::uuid(), 'visitor_hash' => hash('sha256', 'SIMULATED expired visitor'), 'configuration_version' => app(PrivacyPreferences::class)->settings()->version, 'choices' => '[]', 'locale' => 'en', 'action' => 'reject', 'expires_at' => DB::raw("CURRENT_TIMESTAMP - interval '1 day'"), 'created_at' => DB::raw("CURRENT_TIMESTAMP - interval '2 days'")]);
    }

    public function test_private_drafts_explicit_publication_immutable_history_and_scoped_restore(): void
    {
        $id = $this->draft();
        $this->assertNull(app(LegalDocuments::class)->published('terms', 'en'));
        $this->get('/legal/terms')->assertNotFound();
        $this->get('/operator/legal?kind=terms&document_locale=en')->assertOk()->assertInertia(fn ($p) => $p->where('legal.draft.id', $id));
        $published = app(LegalDocuments::class)->publish('terms', 'en', $id);
        $this->get('/legal/terms')->assertOk()->assertInertia(fn ($p) => $p->where('document.id', $published));
        $next = $this->draft(changes: ['content' => 'SIMULATED unpublished private update']);
        $this->get('/legal/terms?revision='.$next)->assertNotFound();
        $restored = app(LegalDocuments::class)->restore('terms', 'en', $next, $published);
        $this->assertSame($published, app(LegalDocuments::class)->published('terms', 'en')['id']);
        $this->assertSame($published, DB::table('legal_document_versions')->where('id', $restored)->value('restored_from'));
        $this->assertSame(4, DB::table('legal_document_versions')->count());
        try {
            DB::table('legal_document_versions')->where('id', $published)->update(['content' => 'changed']);
            $this->fail('Immutable revision changed');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_future_publication_keeps_current_content_and_fallback_discloses_actual_language(): void
    {
        $old = $this->publish();
        $future = $this->publish(changes: ['effective_at' => now()->addDay()->toIso8601String()]);
        $this->assertSame($old, app(LegalDocuments::class)->published('terms', 'pt_BR')['id']);
        $this->get('/legal/terms?document_locale=pt_BR')->assertOk()->assertInertia(fn ($p) => $p->where('document.locale', 'en')->where('document.requested_locale', 'pt_BR')->where('document.fallback', true));
        $this->get('/legal/terms?revision='.$future)->assertNotFound();
        $this->travel(2)->days();
        $this->assertSame($future, app(LegalDocuments::class)->published('terms', 'en')['id']);
    }

    public function test_translation_link_is_reviewable_after_source_update_and_content_is_not_machine_translated(): void
    {
        $source = $this->publish();
        $pt = $this->publish(locale: 'pt_BR', changes: ['source_revision' => $source, 'content' => '# SIMULATED português de autoria explícita']);
        $this->assertFalse(app(LegalDocuments::class)->published('terms', 'pt_BR')['source_changed']);
        $this->publish(changes: ['content' => 'SIMULATED changed English source']);
        $actual = app(LegalDocuments::class)->published('terms', 'pt_BR');
        $this->assertTrue($actual['source_changed']);
        $this->assertSame($pt, $actual['id']);
        $this->assertSame('# SIMULATED português de autoria explícita', $actual['content']);
    }

    public function test_installation_permissions_recent_auth_stale_writes_and_unsafe_markup(): void
    {
        $id = $this->draft();
        try {
            $this->draft(changes: ['content' => '<script>fetch("https://tracker.invalid")</script>']);
            $this->fail('Active HTML allowed');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->post('/operator/legal/terms/en/publish', ['version' => $id, 'publication_confirmed' => true])->assertRedirect();
        $this->postJson('/operator/legal/terms/en/publish', ['version' => $id, 'publication_confirmed' => true])->assertConflict();
        $this->actingAs($this->member)->get('/operator/legal?tenant_id='.Str::uuid())->assertForbidden();
        $this->postJson('/operator/legal/configuration', [])->assertForbidden();
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => 0])->get('/operator/legal')->assertRedirect('/user/confirm-password');
        $this->assertSame(2, DB::table('legal_document_versions')->count());
    }

    public function test_no_tracking_before_choice_banner_disable_cannot_grant_and_withdrawal_removes_affiliate_cookie(): void
    {
        $this->configure();
        $r = Request::create('/');
        $this->assertFalse(app(TrackingConsent::class)->allows($r, 'affiliates'));
        $version = app(PrivacyPreferences::class)->settings()->version;
        $this->postJson('/privacy/preferences', ['version' => $version, 'choices' => [], 'action' => 'accept'])->assertOk()->assertJsonPath('privacy.choices.affiliates', true)->assertCookie(PrivacyPreferences::COOKIE);
        $row = DB::table('privacy_choices')->first();
        $this->assertNotNull($row);
        $this->assertFalse(property_exists($row, 'user_id'));
        $this->assertFalse(property_exists($row, 'ip_address'));
        $this->assertFalse(property_exists($row, 'user_agent'));
        $saved = app(PrivacyPreferences::class)->choose($r, ['version' => $version, 'choices' => ['affiliates' => true], 'action' => 'custom']);
        $r->cookies->set(PrivacyPreferences::COOKIE, $saved['visitor']);
        $this->assertTrue(app(TrackingConsent::class)->allows($r, 'affiliates'));
        $this->withCredentials()->withCookie(PrivacyPreferences::COOKIE, $saved['visitor'])->postJson('/privacy/preferences', ['version' => $version, 'choices' => [], 'action' => 'withdraw'])->assertOk()->assertJsonPath('privacy.choices.affiliates', false)->assertCookieExpired('aiblue_referrals');
        $this->assertFalse(app(TrackingConsent::class)->allows($r, 'affiliates'));
        $this->configure(['banner_enabled' => false]);
        $this->assertFalse(app(TrackingConsent::class)->allows($r, 'affiliates'));
        $this->postJson('/privacy/preferences', ['version' => $version, 'choices' => [], 'action' => 'accept'])->assertConflict();
        $this->assertSame(3, DB::table('privacy_choices')->count());
        Http::assertNothingSent();
    }

    public function test_configuration_versions_invalidate_previous_choices_and_extensions_cannot_claim_necessary(): void
    {
        $contract = app(TrackingConsent::class);
        $contract->register('test.metrics', 'SIMULATED vendor', 'Synthetic local counter', ['simulated_counter'], 'Until withdrawal');
        $this->configure(['purposes' => ['affiliates', 'test.metrics']]);
        $r = Request::create('/');
        $privacy = app(PrivacyPreferences::class);
        $saved = $privacy->choose($r, ['version' => $privacy->settings()->version, 'choices' => ['affiliates' => true, 'test.metrics' => false], 'action' => 'custom']);
        $r->cookies->set(PrivacyPreferences::COOKIE, $saved['visitor']);
        $this->assertTrue($contract->allows($r, 'affiliates'));
        $this->assertFalse($contract->allows($r, 'test.metrics'));
        $this->configure(['purposes' => ['affiliates', 'test.metrics']]);
        $this->assertFalse($contract->allows($r, 'affiliates'));
        try {
            $contract->register('necessary', 'Bad vendor', 'Tracking', ['pixel'], 'Forever');
            $this->fail('Necessary tracking declaration allowed');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(3, DB::table('privacy_config_versions')->count());
        Http::assertNothingSent();
    }

    public function test_terms_require_exact_shown_version_session_and_identity_and_do_not_retroactively_accept(): void
    {
        $published = $this->publish();
        $this->configure(['require_terms' => true, 'reaccept_existing' => true]);
        $this->actingAs($this->member);
        $this->assertTrue(app(TermsAcceptance::class)->pending($this->member));
        $this->assertSame(0, DB::table('legal_acceptances')->count());
        $page = $this->get('/settings/privacy')->assertOk()->assertInertia(fn ($page) => $page->where('termsPending', true));
        $proof = $page->viewData('page')['props']['terms']['proof'];
        $this->withCredentials()->withCookie(config('session.cookie'), app('session')->getId());
        $this->post('/settings/privacy/terms', ['terms_proof' => $proof, 'terms_accepted' => false])->assertSessionHasErrors('terms_accepted');
        $this->post('/settings/privacy/terms', ['terms_proof' => $proof, 'terms_accepted' => true])->assertRedirect('/settings/privacy');
        $this->post('/settings/privacy/terms', ['terms_proof' => $proof, 'terms_accepted' => true])->assertRedirect('/settings/privacy');
        $this->assertSame(1, DB::table('legal_acceptances')->count());
        $this->assertSame($published, DB::table('legal_acceptances')->value('revision_id'));
        $this->assertFalse(app(TermsAcceptance::class)->pending($this->member));
        $this->get('/settings/privacy')->assertOk()->assertInertia(fn ($page) => $page->where('termsPending', false));
        $this->actingAs($this->operator)->postJson('/settings/privacy/terms', ['terms_proof' => $proof, 'terms_accepted' => true])->assertUnprocessable();
        $this->actingAs($this->operator)->withSession(['auth.password_confirmed_at' => time()]);
        $this->publish(changes: ['content' => 'SIMULATED next terms']);
        $this->actingAs($this->member)->postJson('/settings/privacy/terms', ['terms_proof' => $proof, 'terms_accepted' => true])->assertConflict();
        $this->assertSame(1, DB::table('legal_acceptances')->count());
    }

    public function test_reacceptance_does_not_lock_out_reading_security_or_privacy_and_public_registration_policy_stays_closed(): void
    {
        $this->publish();
        $this->configure(['require_terms' => true, 'reaccept_existing' => true]);
        $this->actingAs($this->member)->get('/settings/profile')->assertOk();
        $this->get('/legal/terms')->assertOk();
        $this->get('/settings/privacy')->assertOk();
        $this->postJson('/tenants/'.Str::uuid().'/workspaces/'.Str::uuid().'/projects', [])->assertStatus(428)->assertJsonPath('url', '/settings/privacy');
        $this->post('/locale', ['locale' => 'pt_BR', 'return_to' => '/settings/privacy'])->assertRedirect();
        $this->post('/logout')->assertRedirect('/');
        $this->get('/register')->assertNotFound();
        $this->assertSame(0, DB::table('legal_acceptances')->count());
    }

    public function test_expired_or_forged_choice_does_not_enable_tracking_and_anonymous_preferences_never_merge(): void
    {
        $this->configure();
        $privacy = app(PrivacyPreferences::class);
        $r = Request::create('/');
        $saved = $privacy->choose($r, ['version' => $privacy->settings()->version, 'choices' => [], 'action' => 'accept']);
        $r->cookies->set(PrivacyPreferences::COOKIE, $saved['visitor']);
        $this->assertTrue($privacy->allows($r, 'affiliates'));
        $another = Request::create('/');
        $another->cookies->set(PrivacyPreferences::COOKIE, Str::random(64));
        $this->assertFalse($privacy->allows($another, 'affiliates'));
        $this->travel(181)->days();
        $this->assertFalse($privacy->allows($r, 'affiliates'));
        $this->assertSame(1, DB::table('privacy_choices')->count());
        $this->assertSame(0, DB::table('legal_acceptances')->count());
    }

    public function test_new_registration_cannot_bypass_terms_and_optional_tracking_is_still_off(): void
    {
        $revision = $this->publish();
        $this->configure(['require_terms' => true]);
        app(RegistrationPolicy::class)->configure('verified', DB::table('user_management_settings')->value('version'));
        auth()->logout();
        $this->get('/register')->assertOk();
        $page = $this->get('/register');
        $proof = $page->viewData('page')['props']['termsPresentation']['proof'];
        $this->withCookie(config('session.cookie'), app('session')->getId());
        $data = ['name' => 'SIMULATED registration', 'email' => 'legal-simulated@example.test', 'language' => 'en', 'password' => 'SIMULATED-password-123', 'password_confirmation' => 'SIMULATED-password-123'];
        $before = User::count();
        $this->post('/register', $data)->assertSessionHasErrors('terms_accepted');
        $this->assertSame($before, User::count());
        $this->post('/register', [...$data, 'terms_proof' => $proof, 'terms_accepted' => true])->assertRedirect('/email/verify');
        $new = User::where('email', $data['email'])->firstOrFail();
        $this->assertFalse($new->is_operator);
        $this->assertSame($revision, DB::table('legal_acceptances')->where('user_id', $new->id)->value('revision_id'));
        $this->assertSame(0, DB::table('privacy_choices')->count());
        Http::assertNothingSent();
    }

    public function test_anonymous_reject_is_private_and_does_not_authorize_affiliate_visit_or_fake_purchase(): void
    {
        $this->configure();
        auth()->logout();
        $this->get('/r/'.str_repeat('a', 64))->assertRedirect('/privacy/preferences');
        $this->assertSame(0, DB::table('affiliate_visits')->count());
        $this->withCredentials()->postJson('/privacy/preferences', ['version' => app(PrivacyPreferences::class)->settings()->version, 'choices' => [], 'action' => 'reject'])->assertOk()->assertJsonPath('privacy.choices.affiliates', false)->assertCookie(PrivacyPreferences::COOKIE);
        $this->assertSame(0, DB::table('affiliate_signups')->count());
        $this->assertSame(0, DB::table('affiliate_conversions')->count());
        $this->assertSame(0, DB::table('legal_acceptances')->count());
        $this->get('/login')->assertOk();
        Http::assertNothingSent();
    }

    public function test_concurrent_legal_updates_preserve_both_audit_and_single_winning_version(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl required');
        }
        $id = $this->draft();
        DB::disconnect('pgsql');
        DB::disconnect('migrator');
        $pids = [];
        for ($i = 0; $i < 2; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::purge('pgsql');
                try {
                    $this->draft(changes: ['version' => $id, 'content' => 'SIMULATED competing '.$i]);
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
        $this->assertSame(2, DB::table('legal_document_versions')->count());
    }

    public function test_inventory_vendor_changes_fail_closed_until_operator_review_and_withdrawal_remains_available(): void
    {
        $privacy = app(PrivacyPreferences::class);
        $privacy->register('test.analytics', 'SIMULATED vendor A', 'Local synthetic counter', ['simulated_counter'], 'Until withdrawal');
        $this->configure(['purposes' => ['test.analytics']]);
        $r = Request::create('/');
        $saved = $privacy->choose($r, ['version' => $privacy->settings()->version, 'choices' => [], 'action' => 'accept']);
        $r->cookies->set(PrivacyPreferences::COOKIE, $saved['visitor']);
        $this->assertTrue($privacy->allows($r, 'test.analytics'));
        // Simulate a trusted extension upgrade in a fresh request-scoped registry.
        $this->app->forgetScopedInstances();
        $privacy = app(PrivacyPreferences::class);
        $privacy->register('test.analytics', 'SIMULATED vendor B', 'Changed local counter', ['simulated_counter'], 'Until withdrawal');
        $this->assertFalse($privacy->allows($r, 'test.analytics'));
        $privacy->choose($r, ['version' => $privacy->settings()->version, 'choices' => [], 'action' => 'withdraw']);
        $this->assertFalse($privacy->allows($r, 'test.analytics'));
        $this->assertSame(2, DB::table('privacy_choices')->count());
        Http::assertNothingSent();
    }

    public function test_existing_users_are_not_in_new_account_terms_audience_and_retention_deletes_only_expired_browser_choices(): void
    {
        $this->publish();
        $this->configure(['require_terms' => true, 'reaccept_existing' => false, 'retention_days' => 1]);
        $this->assertFalse(app(TermsAcceptance::class)->required($this->member));
        $new = User::factory()->create();
        $this->assertTrue(app(TermsAcceptance::class)->required($new));
        $p = app(PrivacyPreferences::class);
        $r = Request::create('/');
        $this->expiredChoice();
        $this->travel(2)->days();
        $p->choose(Request::create('/'), ['version' => $p->settings()->version, 'choices' => [], 'action' => 'reject']);
        $this->artisan('privacy:prune-expired')->assertSuccessful();
        $this->assertSame(1, DB::table('privacy_choices')->count());
        $this->assertSame(2, DB::table('legal_document_versions')->count());
        $this->assertSame(0, DB::table('legal_acceptances')->count());
    }

    public function test_malformed_optional_configuration_fails_closed_without_breaking_login_or_operator_repair(): void
    {
        $this->configure();
        foreach (['not-json', 'null', '[1]', '{"vendor":"unexpected"}'] as $bad) {
            DB::table('privacy_settings')->where('id', 1)->update(['purposes' => $bad]);
            $this->app->forgetScopedInstances();
            $this->assertFalse(app(PrivacyPreferences::class)->allows(Request::create('/'), 'affiliates'));
            $this->assertNull(app(PrivacyPreferences::class)->projection(Request::create('/'))['version']);
            $this->assertTrue(app(PrivacyPreferences::class)->projection(Request::create('/'))['inventory_review_required']);
            $this->get('/operator/legal')->assertOk()->assertInertia(fn ($p) => $p->where('privacyConfiguration.configuration.purposes', '[]'));
        }
        auth()->logout();
        $this->get('/login')->assertOk();
        Http::assertNothingSent();
    }

    public function test_browser_choice_history_is_immutable_until_expiry_cleanup(): void
    {
        $this->configure();
        $p = app(PrivacyPreferences::class);
        $p->choose(Request::create('/'), ['version' => $p->settings()->version, 'choices' => [], 'action' => 'reject']);
        $id = DB::table('privacy_choices')->value('id');
        foreach (['update', 'delete'] as $action) {
            try {
                $q = DB::table('privacy_choices')->where('id', $id);
                $action === 'update' ? $q->update(['action' => 'accept']) : $q->delete();
                $this->fail('Immutable browser choice changed');
            } catch (QueryException $e) {
                $this->assertStringContainsString('immutable_privacy_choice', $e->getMessage());
            }
        }
        $this->assertSame('reject', DB::table('privacy_choices')->value('action'));
        $this->travel(181)->days();
        // A fast application clock cannot delete records that the DB still regards as live.
        $this->artisan('privacy:prune-expired')->assertSuccessful();
        $this->assertSame(1, DB::table('privacy_choices')->count());
        $this->expiredChoice();
        $this->artisan('privacy:prune-expired')->assertSuccessful();
        $this->assertSame(1, DB::table('privacy_choices')->count());
    }

    public function test_retention_migration_is_safe_when_a_fresh_test_schema_preserves_postgres_functions(): void
    {
        $this->assertSame('aiblue_platform_test', DB::connection('migrator')->getDatabaseName());
        $this->artisan('migrate:fresh', ['--database' => 'migrator', '--force' => true])->assertSuccessful();
        $this->artisan('migrate:fresh', ['--database' => 'migrator', '--force' => true])->assertSuccessful();
        $this->assertSame(1, (int) DB::scalar("select count(*) from pg_proc where proname='privacy_choice_retention_guard'"));
    }
}
