<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\Commerce\AffiliateConversions;
use App\Platform\Commerce\AffiliateRules;
use App\Platform\Commerce\Affiliates;
use App\Platform\Commerce\AffiliateScope;
use App\Platform\Commerce\Referrals;
use App\Platform\Identity\RegistrationPolicy;
use App\Platform\Privacy\PrivacyPreferences;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AffiliatesTest extends TestCase
{
    use DatabaseMigrations;

    private User $admin;

    private User $member;

    private User $customer;

    private string $tenant;

    private string $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Mail::fake();
        $this->admin = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->member = User::factory()->create();
        $this->customer = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->workspace = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'SIMULATED operator']);
        DB::table('tenant_memberships')->insert([['tenant_id' => $this->tenant, 'user_id' => $this->admin->id, 'role' => 'admin'], ['tenant_id' => $this->tenant, 'user_id' => $this->member->id, 'role' => 'member']]);
        DB::table('workspaces')->insert(['id' => $this->workspace, 'tenant_id' => $this->tenant, 'name' => 'SIMULATED workspace']);
        foreach ([$this->admin, $this->member] as $u) {
            DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->workspace, 'user_id' => $u->id]);
        }
        DB::setDefaultConnection('pgsql');
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
        $this->within(fn () => app(Affiliates::class)->configure($this->workspace, true, 0));
        $privacy = app(PrivacyPreferences::class);
        $privacy->configure(['version' => $privacy->settings()->version, 'banner_enabled' => true, 'purposes' => ['affiliates'], 'require_terms' => false, 'reaccept_existing' => false, 'retention_days' => 180]);
        $choice = $privacy->choose(request(), ['version' => $privacy->settings()->version, 'choices' => [], 'action' => 'accept']);
        request()->cookies->set(PrivacyPreferences::COOKIE, $choice['visitor']);
        $this->withCookie(PrivacyPreferences::COOKIE, $choice['visitor']);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(callable $fn): mixed
    {
        return app(TenantContext::class)->run(auth()->id(), $this->tenant, $fn(...));
    }

    private function managed(callable $fn): mixed
    {
        return $this->within(fn () => app(AffiliateScope::class)->managed($this->workspace, $fn(...)));
    }

    private function rule(array $changes = []): array
    {
        return [...['type' => 'percentage', 'rate' => '12.5', 'currency' => 'BRL', 'products' => ['plan:synthetic'], 'basis' => 'eligible_amount', 'eligibility' => 'one_time', 'rounding' => 'half_up', 'conflict_policy' => 'first_touch', 'window_days' => 14, 'refund_policy' => 'reverse', 'deactivation_policy' => 'stop_unconverted', 'effective_from' => now()->subMinute()->toIso8601String(), 'effective_until' => null], ...$changes];
    }

    private function program(array $changes = []): array
    {
        return $this->within(function () use ($changes) {
            $a = app(Affiliates::class);
            $p = $a->create($this->workspace, ['name' => 'SIMULATED program', 'payment_account' => 'synthetic-operator-account']);
            $a->rule($this->workspace, $p, 1, $this->rule($changes));
            $a->update($this->workspace, $p, ['name' => 'SIMULATED program', 'payment_account' => 'synthetic-operator-account', 'status' => 'active', 'version' => 2]);
            $affiliate = $a->affiliate($this->workspace, $p, ['name' => 'SIMULATED affiliate', 'user_id' => $this->member->id, 'status' => 'active']);
            $link = $a->link($this->workspace, $p, $affiliate);
            $url = $a->listing($this->workspace, ['program' => $p])['links'][0]['url'];

            return [$p, $affiliate, $link, basename($url)];
        });
    }

    private function attributed(array $changes = []): array
    {
        $result = $this->program($changes);
        $cookie = app(Referrals::class)->visit($result[3], null)['cookie'];
        app(Referrals::class)->registered($this->customer, $cookie);

        return $result;
    }

    private function event(string $program, array $changes = []): array
    {
        return [...['schema_version' => 1, 'program_id' => $program, 'provider' => 'synthetic', 'payment_account' => 'synthetic-operator-account', 'external_id' => 'event-'.Str::uuid(), 'type' => 'purchase.confirmed', 'purchase_id' => 'purchase-1', 'customer_user_id' => $this->customer->id, 'customer_reference' => 'synthetic-customer', 'product' => 'plan:synthetic', 'currency' => 'BRL', 'amount_minor' => '10000', 'eligible_minor' => '8000', 'occurred_at' => now()->toIso8601String()], ...$changes];
    }

    private function refuses(callable $fn, int $status): void
    {
        try {
            $fn();
            $this->fail('Expected refusal');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    public function test_draft_has_no_invented_policy_and_cannot_activate_or_dispatch_financial_work(): void
    {
        $this->within(function () {
            $a = app(Affiliates::class);
            $id = $a->create($this->workspace, ['name' => 'Draft']);
            $this->assertSame('draft', $a->listing($this->workspace, [])['selected']->status);
            $this->refuses(fn () => $a->update($this->workspace, $id, ['name' => 'Draft', 'status' => 'active', 'version' => 1]), 422);
        });
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_installation_program_never_exposes_operator_program_or_grants_core(): void
    {
        [$p] = $this->program();
        $global = app(Affiliates::class)->create(null, ['name' => 'SIMULATED aiBlue sales']);
        $view = app(Affiliates::class)->listing(null, []);
        $this->assertSame($global, $view['selected']->id);
        $this->refuses(fn () => app(Affiliates::class)->listing(null, ['program' => $p]), 404);
        $this->managed(fn () => $this->assertSame(0, DB::table('ai_core_entitlements')->count()));
        $this->assertSame(0, DB::table('affiliate_programs')->count(), 'No context must fail closed');
        $this->actingAs($this->member);
        $this->get('/operator/affiliates')->assertForbidden();
        $this->refuses(fn () => $this->within(fn () => app(Affiliates::class)->create($this->workspace, ['name' => 'forged'])), 403);
    }

    public function test_opaque_visit_and_signup_do_not_confirm_sale_or_add_memberships(): void
    {
        [$p, , , $token] = $this->program();
        $this->get('/r/'.$token.'?next=https://invalid.example')->assertRedirect('/login')->assertHeader('Referrer-Policy', 'no-referrer');
        $cookie = app(Referrals::class)->visit($token, null)['cookie'];
        app(Referrals::class)->registered($this->customer, $cookie);
        app(Referrals::class)->registered($this->customer, $cookie);
        app(Referrals::class)->registered($this->customer, '["forged-opaque-cookie"]');
        $this->managed(function () use ($p) {
            $this->assertSame(1, DB::table('affiliate_signups')->where('program_id', $p)->count());
            $this->assertSame(0, DB::table('affiliate_conversions')->count());
            $this->assertSame(0, DB::table('affiliate_commissions')->count());
            $this->assertSame(0, DB::table('tenant_memberships')->where('user_id', $this->customer->id)->count());
        });
    }

    public function test_deactivation_preserves_prior_attribution_and_blocks_new_cookie_use(): void
    {
        [$p, , $link, $token] = $this->attributed();
        $cookie = app(Referrals::class)->visit($token, null)['cookie'];
        $this->within(fn () => app(Affiliates::class)->linkStatus($this->workspace, $p, $link, 1, false));
        $this->get('/r/'.$token)->assertNotFound();
        app(Referrals::class)->registered(User::factory()->create(), $cookie);
        $this->managed(fn () => $this->assertSame(1, DB::table('affiliate_signups')->count()));
    }

    public function test_conversion_duplicate_conflict_exact_rounding_and_simulated_totals(): void
    {
        [$p] = $this->attributed();
        $event = $this->event($p);
        $id = $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $event));
        $reversed = array_reverse($event, true);
        $this->assertSame($id, $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $reversed)));
        $this->refuses(fn () => $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, [...$event, 'amount_minor' => '20000'])), 409);
        $this->managed(function () use ($p) {
            $this->assertSame(1, DB::table('affiliate_conversions')->count());
            $this->assertSame('1000', DB::table('affiliate_commissions')->value('amount_minor'));
            $totals = app(Affiliates::class)->listing($this->workspace, ['program' => $p])['totals_minor'];
            $this->assertSame('1000', $totals['simulated:BRL']['pending']);
            $this->assertArrayNotHasKey('real:BRL', $totals);
        });
        $this->refuses(fn () => $this->within(fn () => app(AffiliateConversions::class)->authenticated($this->workspace, $event)), 422);
        Http::assertNothingSent();
    }

    public function test_rule_changes_do_not_reprice_prior_purchase_and_refunds_append_once(): void
    {
        [$p] = $this->attributed();
        $event = $this->event($p);
        $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $event));
        $this->within(fn () => app(Affiliates::class)->rule($this->workspace, $p, 3, $this->rule(['rate' => '99'])));
        $refund = $this->event($p, ['type' => 'purchase.refunded', 'amount_minor' => '5000', 'eligible_minor' => '4000']);
        $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $refund));
        $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $refund));
        $this->managed(function () {
            $this->assertSame(['-500', '1000'], DB::table('affiliate_commissions')->orderBy('amount_minor')->pluck('amount_minor')->all());
            $this->assertSame(2, DB::table('affiliate_payment_events')->count());
            $this->assertSame(1, DB::table('affiliate_conversions')->count());
        });
        $this->refuses(fn () => $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $this->event($p, ['type' => 'purchase.refunded', 'amount_minor' => '6000', 'eligible_minor' => '4800']))), 422);
    }

    public function test_paid_requires_approval_reference_and_idempotence_and_own_view_is_private(): void
    {
        [$p] = $this->attributed();
        $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $this->event($p)));
        $id = $this->managed(fn () => DB::table('affiliate_commissions')->value('id'));
        $d = ['status' => 'paid', 'version' => 1, 'reference' => 'SIMULATED receipt reference', 'idempotency_key' => (string) Str::uuid()];
        $this->refuses(fn () => $this->within(fn () => app(Affiliates::class)->transition($this->workspace, $p, $id, $d)), 422);
        $this->within(fn () => app(Affiliates::class)->transition($this->workspace, $p, $id, [...$d, 'status' => 'approved', 'idempotency_key' => (string) Str::uuid()]));
        $d['version'] = 2;
        $this->within(fn () => app(Affiliates::class)->transition($this->workspace, $p, $id, $d));
        $this->within(fn () => app(Affiliates::class)->transition($this->workspace, $p, $id, $d));
        $this->actingAs($this->member);
        $own = app(Affiliates::class)->ownResults();
        $this->assertCount(1, $own);
        $this->assertSame('paid', $own[0]['commissions'][0]->status);
        $this->assertObjectNotHasProperty('customer_reference', $own[0]['commissions'][0]);
        $this->assertObjectNotHasProperty('purchase_id', $own[0]['commissions'][0]);
        $this->actingAs($this->customer);
        $this->assertSame([], app(Affiliates::class)->ownResults());
    }

    public function test_fixed_currency_rounding_and_large_values_are_exact_without_float(): void
    {
        $rules = app(AffiliateRules::class);
        $this->assertSame('1001', $rules->commission($this->rule(['type' => 'fixed', 'rate' => '10.01']), '900000000000000000000000000000'));
        $this->assertSame('2', $rules->commission($this->rule(['rate' => '12.5', 'rounding' => 'half_up']), '12'));
        $this->assertSame('1', $rules->commission($this->rule(['rate' => '12.5', 'rounding' => 'floor']), '12'));
        $this->assertSame('112500000000000000000000000000', $rules->commission($this->rule(['rate' => '12.5']), '900000000000000000000000000000'));
        $this->expectException(ValidationException::class);
        $rules->validate($this->rule(['type' => 'fixed', 'rate' => '10.001']));
    }

    public function test_first_and_last_touch_rules_are_explicit_and_preserve_signed_attribution(): void
    {
        foreach (['first_touch', 'last_touch'] as $conflict) {
            [$p, $a, , $token] = $this->program(['conflict_policy' => $conflict]);
            $second = $this->within(fn () => app(Affiliates::class)->affiliate($this->workspace, $p, ['name' => 'SIMULATED second affiliate', 'status' => 'active']));
            $this->within(fn () => app(Affiliates::class)->link($this->workspace, $p, $second));
            $links = $this->within(fn () => app(Affiliates::class)->listing($this->workspace, ['program' => $p])['links']);
            $secondToken = basename($links->firstWhere('affiliate_id', $second)['url']);
            $r = app(Referrals::class);
            $cookie = $r->visit($token, null)['cookie'];
            $cookie = $r->visit($secondToken, $cookie)['cookie'];
            $r->registered($this->customer, $cookie);
            $this->managed(fn () => $this->assertSame($conflict === 'first_touch' ? $a : $second, DB::table('affiliate_signups')->where('program_id', $p)->value('affiliate_id')));
        }
    }

    public function test_expired_attribution_never_creates_a_sale_and_deactivation_policy_is_frozen(): void
    {
        [$p] = $this->attributed(['window_days' => 1, 'deactivation_policy' => 'stop_unconverted']);
        $this->travel(2)->days();
        $this->refuses(fn () => $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $this->event($p))), 422);
        $this->managed(fn () => $this->assertSame(0, DB::table('affiliate_conversions')->count()));
        $this->travelBack();
        $this->within(fn () => app(Affiliates::class)->update($this->workspace, $p, ['name' => 'Inactive', 'payment_account' => 'synthetic-operator-account', 'status' => 'inactive', 'version' => 3]));
        $this->refuses(fn () => $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $this->event($p))), 422);
    }

    public function test_recurring_requires_cycle_evidence_and_same_cycle_cannot_earn_twice(): void
    {
        [$p] = $this->attributed(['eligibility' => 'recurring']);
        $this->refuses(fn () => $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $this->event($p))), 422);
        $first = $this->event($p, ['subscription_reference' => 'SIMULATED subscription', 'period_reference' => '2026-11']);
        $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $first));
        $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, [...$first, 'external_id' => 'different-event', 'purchase_id' => 'different-purchase']));
        $this->managed(function () {
            $this->assertSame(1, DB::table('affiliate_commissions')->count());
            $this->assertSame('1000', DB::table('affiliate_commissions')->value('amount_minor'));
        });
    }

    public function test_browser_reports_incomplete_activation_as_recoverable_validation_and_member_is_denied(): void
    {
        $id = $this->within(fn () => app(Affiliates::class)->create($this->workspace, ['name' => 'SIMULATED draft']));
        $root = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/administration/affiliates';
        $this->from($root)->put($root.'/programs/'.$id, ['name' => 'SIMULATED draft', 'status' => 'active', 'version' => 1])->assertRedirect($root)->assertSessionHasErrors(['affiliate' => 'affiliate_complete_rule_before_activation']);
        $this->get($root)->assertOk();
        $this->actingAs($this->member);
        $this->get($root)->assertForbidden();
        $this->put($root.'/programs/'.$id, ['name' => 'forged', 'status' => 'inactive', 'version' => 1])->assertForbidden();
    }

    public function test_concurrent_duplicate_payment_events_create_one_conversion_and_one_commission(): void
    {
        [$p] = $this->attributed();
        $event = $this->event($p);
        DB::purge('pgsql');
        DB::purge('migrator');
        $children = [];
        for ($i = 0; $i < 2; $i++) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                DB::purge('pgsql');
                DB::purge('migrator');
                try {
                    $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $event));
                    exit(0);
                } catch (\Throwable) {
                    exit(3);
                }
            }
            $children[] = $pid;
        }
        foreach ($children as $child) {
            pcntl_waitpid($child, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));
        }
        DB::purge('pgsql');
        DB::purge('migrator');
        $this->managed(function () {
            $this->assertSame(1, DB::table('affiliate_conversions')->count());
            $this->assertSame(1, DB::table('affiliate_payment_events')->count());
            $this->assertSame(1, DB::table('affiliate_commissions')->count());
            $this->assertSame('1000', DB::table('affiliate_commissions')->value('amount_minor'));
        });
    }

    public function test_scope_can_be_disabled_and_reenabled_without_destroying_history_or_enabling_other_sales_scopes(): void
    {
        [$p, , , $token] = $this->attributed();
        $event = $this->event($p);
        $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $event));
        $before = $this->managed(fn () => [DB::table('affiliate_conversions')->count(), DB::table('affiliate_commissions')->count(), DB::table('affiliate_visits')->count()]);
        $this->assertSame(['enabled' => false, 'version' => 0], app(Affiliates::class)->settings(null));
        $this->within(fn () => app(Affiliates::class)->configure($this->workspace, false, 1));
        $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $event));
        $this->refuses(fn () => app(Referrals::class)->visit($token, null), 404);
        $this->refuses(fn () => $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, $this->event($p, ['purchase_id' => 'new-purchase']))), 422);
        $this->managed(fn () => $this->assertSame($before, [DB::table('affiliate_conversions')->count(), DB::table('affiliate_commissions')->count(), DB::table('affiliate_visits')->count()]));
        $this->within(fn () => app(AffiliateConversions::class)->simulate($this->workspace, [...$event, 'external_id' => 'refund-while-disabled', 'type' => 'purchase.refunded', 'amount_minor' => '1000', 'eligible_minor' => '800']));
        $this->managed(fn () => $this->assertSame(2, DB::table('affiliate_commissions')->count()));
        $this->refuses(fn () => $this->within(fn () => app(Affiliates::class)->configure($this->workspace, true, 1)), 409);
        $this->within(fn () => app(Affiliates::class)->configure($this->workspace, true, 2));
        $this->assertNotEmpty(app(Referrals::class)->visit($token, null)['cookie']);
        $this->assertFalse(app(Affiliates::class)->settings(null)['enabled']);
        $this->actingAs($this->member);
        $this->refuses(fn () => $this->within(fn () => app(Affiliates::class)->configure($this->workspace, false, 3)), 403);
    }

    public function test_paginated_links_and_affiliates_are_not_lost_after_the_first_page(): void
    {
        [$p] = $this->program();
        $this->within(function () use ($p) {
            $a = app(Affiliates::class);
            for ($i = 0; $i < 27; $i++) {
                $id = $a->affiliate($this->workspace, $p, ['name' => 'SIMULATED page '.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'status' => 'active']);
                $a->link($this->workspace, $p, $id);
            }
            $one = $a->listing($this->workspace, ['program' => $p]);
            $two = $a->listing($this->workspace, ['program' => $p, 'affiliates_page' => 2, 'links_page' => 2]);
            $this->assertCount(25, $one['affiliates']);
            $this->assertCount(3, $two['affiliates']);
            $this->assertCount(25, $one['links']);
            $this->assertCount(3, $two['links']);
            $this->assertSame([], array_intersect($one['links']->pluck('id')->all(), $two['links']->pluck('id')->all()));
            $this->assertSame(28, $two['pagination']['links']['total']);
        });
    }

    public function test_foreign_tenant_program_and_workspace_cannot_be_managed_even_by_an_installation_operator(): void
    {
        $foreign = (string) Str::uuid();
        $workspace = (string) Str::uuid();
        DB::connection('migrator')->table('tenants')->insert(['id' => $foreign, 'name' => 'SIMULATED foreign']);
        DB::connection('migrator')->table('workspaces')->insert(['id' => $workspace, 'tenant_id' => $foreign, 'name' => 'SIMULATED foreign']);
        $this->refuses(fn () => $this->within(fn () => app(Affiliates::class)->configure($workspace, true, 0)), 404);
        $this->get('/tenants/'.$foreign.'/workspaces/'.$workspace.'/administration/affiliates')->assertForbidden();
        $this->put('/tenants/'.$foreign.'/workspaces/'.$workspace.'/administration/affiliates/settings', ['enabled' => true, 'version' => 0])->assertForbidden();
        $this->managed(fn () => $this->assertSame(0, DB::table('affiliate_scope_settings')->where('workspace_id', $workspace)->count()));
    }

    public function test_real_registration_route_uses_only_the_sealed_referral_and_preserves_approval_policy(): void
    {
        Notification::fake();
        [, $affiliate, , $token] = $this->program();
        app(RegistrationPolicy::class)->configure('approval', 1);
        $cookie = app(Referrals::class)->visit($token, null)['cookie'];
        $this->post('/logout')->assertRedirect();
        $this->withCookie(Referrals::COOKIE, $cookie)->post('/register', ['email' => 'SIMULATED-registration@example.test', 'name' => 'SIMULATED registration', 'password' => 'SIMULATED-password-123', 'password_confirmation' => 'SIMULATED-password-123', 'language' => 'en', 'affiliate_id' => (string) Str::uuid()])->assertRedirect('/login');
        $user = User::where('email', 'simulated-registration@example.test')->firstOrFail();
        $this->assertSame('pending', $user->account_status);
        $this->assertNull($user->email_verified_at);
        $this->assertFalse($user->is_operator);
        $this->assertFalse(DB::table('tenant_memberships')->where('user_id', $user->id)->exists());
        $this->actingAs($this->admin);
        $this->managed(function () use ($user, $affiliate) {
            $this->assertSame($affiliate, DB::table('affiliate_signups')->where('customer_user_id', $user->id)->value('affiliate_id'));
            $this->assertSame(0, DB::table('affiliate_conversions')->count());
            $this->assertSame(0, DB::table('affiliate_commissions')->count());
        });
    }

    public function test_workspace_administrator_can_toggle_only_its_scope_and_revocation_is_enforced(): void
    {
        DB::connection('migrator')->table('workspace_memberships')->where('workspace_id', $this->workspace)->where('user_id', $this->member->id)->update(['role' => 'admin']);
        $this->actingAs($this->member)->withSession(['auth.password_confirmed_at' => time()]);
        $root = '/tenants/'.$this->tenant.'/workspaces/'.$this->workspace.'/administration/affiliates';
        $this->from($root)->put($root.'/settings', ['enabled' => false, 'version' => 1])->assertRedirect($root);
        $this->assertFalse($this->within(fn () => app(Affiliates::class)->settings($this->workspace)['enabled']));
        $this->put('/operator/affiliates/settings', ['enabled' => true, 'version' => 0])->assertForbidden();
        DB::connection('migrator')->table('workspace_memberships')->where('workspace_id', $this->workspace)->where('user_id', $this->member->id)->update(['role' => 'member']);
        $this->put($root.'/settings', ['enabled' => true, 'version' => 2])->assertForbidden();
        $this->actingAs($this->admin);
        $this->assertSame(['enabled' => false, 'version' => 2], $this->within(fn () => app(Affiliates::class)->settings($this->workspace)));
    }
}
