<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Identity\IdentityProviderFactory;
use App\Platform\Identity\SocialTwoFactorLoginResponse;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Socialite\Two\AbstractProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SocialAuthenticationTest extends TestCase
{
    use DatabaseMigrations;

    private SimulatedIdentityHttp $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['identity.origin' => 'http://localhost:8081']);
        // Keep relative fixture requests/assertions on the trusted OAuth origin, independent of APP_URL.
        app('url')->forceRootUrl('http://localhost:8081');
        Cache::flush();
        Http::preventStrayRequests();
        $this->http = new SimulatedIdentityHttp;
        $this->app->instance(IdentityProviderFactory::class, $this->http);
    }

    private function configure(string $provider = 'google'): void
    {
        DB::table('identity_providers')->where('provider', $provider)->update(['enabled' => true, 'client_id' => 'synthetic-client', 'client_secret' => Crypt::encryptString('synthetic-client-secret')]);
    }

    private function connect(User $user, string $provider = 'google', string $subject = 'stable-subject'): void
    {
        DB::table('connected_identities')->insert(['provider' => $provider, 'subject' => $subject, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function begin(string $provider = 'google', bool $link = false, bool $register = false): array
    {
        $response = $this->post($link ? '/settings/connected-accounts/'.$provider : '/auth/'.$provider.($register ? '/register' : '/redirect'));
        $response->assertRedirect();
        // Unlike a browser, Laravel's HTTP test client has no automatic cookie jar.
        $this->withCookie(config('session.cookie'), session()->getId());
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $parameters);
        $this->assertSame('S256', $parameters['code_challenge_method']);
        $this->assertSame('http://localhost:8081/auth/'.$provider.'/callback', $parameters['redirect_uri']);
        $this->assertSame($provider === 'google' ? 'openid profile email' : '', $parameters['scope']);
        $verifier = session('code_verifier');
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), $parameters['code_challenge']);

        return $parameters;
    }

    private function completeCallback(array $parameters, string $provider = 'google')
    {
        $response = $this->get('/auth/'.$provider.'/callback?'.http_build_query(['state' => $parameters['state'], 'code' => 'synthetic-single-use-code']));
        $this->withCookie(config('session.cookie'), session()->getId());

        return $response;
    }

    public function test_google_and_github_registration_require_local_password_and_email_verification(): void
    {
        DB::table('user_management_settings')->where('id', 1)->update(['registration_policy' => 'verified']);
        foreach (['google', 'github'] as $provider) {
            Auth::logout();
            $this->flushSession();
            $this->configure($provider);
            $flow = $this->begin($provider, register: true);
            $this->completeCallback($flow, $provider)->assertRedirect('/register/complete');
            $this->assertGuest();
            $this->assertDatabaseMissing('connected_identities', ['provider' => $provider]);
            $this->get('/register/complete')->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('auth/register')->where('completion.email', null)->missing('completion.subject'));
            $this->post('/register/complete', ['name' => 'Synthetic registrant'])->assertSessionHasErrors('password');
            $email = $provider.'-registration@example.test';
            $password = 'synthetic-local-1234';
            $this->post('/register/complete', ['name' => 'Synthetic Account', 'email' => $email,
                'language' => 'en', 'password' => $password, 'password_confirmation' => $password])
                ->assertRedirect('/email/verify')->assertSessionMissing('auth.password_confirmed_at')
                ->assertSessionMissing('identity.registration');
            $user = User::where('email', $email)->firstOrFail();
            $this->assertFalse($user->hasVerifiedEmail());
            $this->assertTrue(Hash::check($password, $user->password));
            $this->assertDatabaseHas('connected_identities', ['provider' => $provider, 'subject' => 'stable-subject', 'user_id' => $user->id]);
            $this->assertDatabaseCount('tenant_memberships', 0);
        }
    }

    public function test_social_registration_obeys_invitation_and_approval_policy(): void
    {
        $settings = DB::table('user_management_settings')->where('id', 1);
        $settings->update(['registration_policy' => 'invitation']);
        $this->configure();
        $this->get('/register')->assertNotFound();
        $this->post('/auth/google/register')->assertRedirect('/login');
        $this->assertSame(0, $this->http->calls);

        $settings->update(['registration_policy' => 'approval']);
        $this->completeCallback($this->begin(register: true))->assertRedirect('/register/complete');
        $this->post('/register/complete', ['name' => 'Synthetic pending', 'email' => 'pending@example.test', 'language' => 'en',
            'password' => 'synthetic-local-1234', 'password_confirmation' => 'synthetic-local-1234'])->assertRedirect('/login');
        $user = User::where('email', 'pending@example.test')->firstOrFail();
        $this->assertFalse($user->isActive());
        $this->assertGuest();
        $this->assertDatabaseHas('connected_identities', ['user_id' => $user->id, 'provider' => 'google']);
        $this->completeCallback($this->begin())->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_registration_collision_or_provider_change_leaves_no_duplicate_or_partial_account(): void
    {
        DB::table('user_management_settings')->where('id', 1)->update(['registration_policy' => 'verified']);
        $this->configure();
        $existing = User::factory()->create();
        $this->completeCallback($this->begin(register: true))->assertRedirect('/register/complete');
        $data = ['name' => 'Synthetic duplicate', 'email' => $existing->email, 'language' => 'en',
            'password' => 'synthetic-local-1234', 'password_confirmation' => 'synthetic-local-1234'];
        $this->post('/register/complete', $data)->assertSessionHasErrors('email');
        $this->assertDatabaseCount('connected_identities', 0);
        $this->connect($existing);
        $data['email'] = 'unlinked@example.test';
        $this->post('/register/complete', $data)->assertSessionHasErrors('email');
        $this->assertDatabaseMissing('users', ['email' => $data['email']]);
        $this->assertDatabaseCount('connected_identities', 1);

        DB::table('connected_identities')->where('user_id', $existing->id)->delete();
        DB::table('identity_providers')->where('provider', 'google')->update(['enabled' => false]);
        $this->post('/register/complete', $data)->assertRedirect('/register');
        $this->assertDatabaseMissing('users', ['email' => $data['email']]);
        $this->assertGuest();
    }

    public function test_configured_buttons_and_successful_code_flows_do_not_grant_membership_or_password_confirmation(): void
    {
        foreach (['google', 'github'] as $provider) {
            Auth::logout();
            $this->flushSession();
            $this->configure($provider);
            $user = User::factory()->create();
            $this->connect($user, $provider);
            $this->get('/login')->assertOk()->assertInertia(fn (Assert $p) => $p->has('socialProviders')->where('socialProviders', fn ($v) => in_array($provider, $v->all())));
            $flow = $this->begin($provider);
            $oldSession = session()->getId();
            $verifier = session('code_verifier');
            $this->completeCallback($flow, $provider)->assertRedirect('/chat')->assertSessionMissing('auth.password_confirmed_at');
            $this->assertAuthenticatedAs($user);
            $this->assertNotSame($oldSession, session()->getId());
            $this->assertDatabaseCount('tenant_memberships', 0);
            $this->assertDatabaseCount('workspace_memberships', 0);
            $this->assertFalse($user->fresh()->is_operator);
            $this->assertSame($verifier, $this->http->tokenFields['code_verifier']);
            $this->assertSame(1, DB::table('identity_flows')->whereNotNull('consumed_at')->count());
            DB::table('identity_flows')->delete(); // Dedicated ephemeral test fixtures only.
        }
    }

    public function test_mfa_is_required_before_social_login_and_does_not_confirm_the_password(): void
    {
        $this->assertInstanceOf(SocialTwoFactorLoginResponse::class, app(TwoFactorLoginResponse::class));
        $this->configure();
        $secret = app(Google2FA::class)->generateSecretKey();
        $user = User::factory()->withTwoFactor()->create(['is_operator' => true, 'two_factor_secret' => encrypt($secret)]);
        $this->connect($user);
        $flow = $this->begin();
        $this->completeCallback($flow)->assertRedirect('/two-factor-challenge')->assertSessionHas('login.id', $user->id)->assertSessionHas('identity.mfa', true)->assertSessionMissing('auth.password_confirmed_at');
        $this->assertGuest();
        $this->get('/operator/authentication')->assertRedirect('/login');
        $this->post('/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors();
        $this->assertGuest();
        $code = app(Google2FA::class)->getCurrentOtp($secret);
        $this->post('/two-factor-challenge', ['code' => $code])->assertRedirect('/chat');
        $this->assertAuthenticatedAs($user);
        $this->get('/operator/authentication')->assertRedirect('/user/confirm-password');
    }

    public function test_social_mfa_rechecks_disable_disconnect_and_expiry_before_authentication(): void
    {
        foreach (['disabled', 'disconnected', 'expired'] as $case) {
            $this->flushSession();
            $this->configure();
            $user = User::factory()->withTwoFactor()->create();
            $this->connect($user, 'google', 'stable-subject');
            $flow = $this->begin();
            $this->completeCallback($flow)->assertRedirect('/two-factor-challenge');
            if ($case === 'disabled') {
                DB::table('identity_providers')->where('provider', 'google')->update(['enabled' => false]);
            } elseif ($case === 'disconnected') {
                DB::table('connected_identities')->where('user_id', $user->id)->delete();
            } else {
                $binding = session('identity.mfa_binding');
                $binding['expires_at'] = time() - 1;
                session()->put('identity.mfa_binding', $binding);
                session()->save();
            }
            $calls = $this->http->calls;
            $this->post('/two-factor-challenge', ['code' => '000000'])->assertRedirect('/login')->assertSessionMissing('login.id');
            $this->assertGuest();
            $this->assertSame($calls, $this->http->calls);
            DB::table('connected_identities')->where('user_id', $user->id)->delete();
        }
    }

    public function test_switching_to_password_discards_pending_social_flow_without_changing_password_mfa(): void
    {
        $this->configure();
        $social = User::factory()->withTwoFactor()->create();
        $this->connect($social);
        $flow = $this->begin();
        $this->completeCallback($flow)->assertSessionHas('identity.mfa', true);
        $secret = app(Google2FA::class)->generateSecretKey();
        $passwordUser = User::factory()->withTwoFactor()->create(['two_factor_secret' => encrypt($secret)]);
        session()->put('url.intended', '/settings/profile');
        session()->save();
        $this->post('/login', ['email' => $passwordUser->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge')->assertSessionMissing('identity.mfa')->assertSessionMissing('identity.mfa_binding')->assertSessionHas('login.id', $passwordUser->id);
        $this->assertGuest();
        $code = app(Google2FA::class)->getCurrentOtp($secret);
        $this->post('/two-factor-challenge', ['code' => $code])->assertRedirect('/settings/profile');
        $this->assertAuthenticatedAs($passwordUser);
    }

    public function test_email_collision_and_uninvited_identity_never_create_or_merge_accounts(): void
    {
        $this->configure();
        User::factory()->create(['email' => 'same-email@example.test']);
        $flow = $this->begin();
        $this->completeCallback($flow)->assertRedirect('/login')->assertSessionHas('identityError');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('connected_identities', 0);
        $this->assertDatabaseCount('tenant_memberships', 0);
        $this->assertDatabaseCount('workspace_memberships', 0);
        $this->assertSame('same-email@example.test', User::first()->email);
    }

    public function test_state_mismatch_expiry_replay_and_wrong_provider_never_exchange_a_token(): void
    {
        $this->configure();
        $this->configure('github');
        $flow = $this->begin();
        $this->completeCallback(['state' => 'wrong'])->assertRedirect('/login')->assertSessionHas('identityError');
        $this->assertSame(0, $this->http->calls);
        $flow = $this->begin();
        DB::table('identity_flows')->where('state_hash', hash('sha256', $flow['state']))->update(['expires_at' => now()->subSecond()]);
        $this->completeCallback($flow)->assertRedirect('/login');
        $this->assertSame(0, $this->http->calls);
        $flow = $this->begin();
        $this->completeCallback($flow, 'github')->assertRedirect('/login');
        $this->assertSame(0, $this->http->calls);
        $flow = $this->begin();
        DB::table('identity_flows')->where('state_hash', hash('sha256', $flow['state']))->update(['consumed_at' => now()]);
        $this->completeCallback($flow)->assertRedirect('/login');
        $this->assertSame(0, $this->http->calls);
    }

    public function test_consent_denial_and_upstream_failure_are_localized_safe_and_consume_the_flow(): void
    {
        $this->configure();
        $flow = $this->begin();
        $this->get('/auth/google/callback?'.http_build_query(['state' => $flow['state'], 'error' => 'access_denied', 'error_description' => 'DO NOT REFLECT THIS']))->assertRedirect('/login')->assertSessionHas('identityError', 'Authorization was cancelled. Your password login is still available.');
        $this->assertSame(0, $this->http->calls);
        $this->assertNotNull(DB::table('identity_flows')->value('consumed_at'));
        $flow = $this->begin();
        $this->http->fault = 'http';
        $this->completeCallback($flow)->assertRedirect('/login')->assertSessionHas('identityError', 'Provider authentication failed. No account was changed. Try starting again or use your password.');
        $calls = $this->http->calls;
        $this->completeCallback($flow)->assertRedirect('/login');
        $this->assertSame($calls, $this->http->calls);
        $this->assertGuest();
    }

    public function test_google_rejects_invalid_oidc_claims_signatures_and_userinfo_subject(): void
    {
        $this->configure();
        $user = User::factory()->create();
        $this->connect($user);
        foreach (['nonce', 'aud', 'iss', 'exp', 'azp', 'signature', 'userinfo'] as $fault) {
            $this->http->fault = $fault;
            $flow = $this->begin();
            $this->completeCallback($flow)->assertRedirect('/login')->assertSessionHas('identityError');
            $this->assertGuest();
            $this->assertDatabaseCount('connected_identities', 1);
        }
    }

    public function test_explicit_authenticated_link_unlink_and_stable_subject_survive_changed_email(): void
    {
        $this->configure();
        $user = User::factory()->create(['email' => 'local@example.test']);
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $flow = $this->begin(link: true);
        $this->completeCallback($flow)->assertRedirect('/settings/connected-accounts');
        $this->assertDatabaseHas('connected_identities', ['user_id' => $user->id, 'provider' => 'google', 'subject' => 'stable-subject']);
        $this->assertSame('local@example.test', $user->fresh()->email);
        $this->get('/settings/connected-accounts')->assertOk()->assertInertia(fn (Assert $p) => $p->where('accounts.0.connected', true)->missing('subject')->missing('token'));
        $this->delete('/settings/connected-accounts/google')->assertRedirect();
        $this->assertDatabaseCount('connected_identities', 0);
    }

    public function test_linking_cannot_claim_another_users_identity_or_use_another_session_or_account(): void
    {
        $this->configure();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->connect($first);
        $this->actingAs($second)->withSession(['auth.password_confirmed_at' => time()]);
        $flow = $this->begin(link: true);
        $this->completeCallback($flow)->assertSessionHas('identityError');
        $this->assertDatabaseHas('connected_identities', ['user_id' => $first->id]);
        $flow = $this->begin(link: true);
        $this->actingAs($first);
        $calls = $this->http->calls;
        $this->completeCallback($flow)->assertSessionHas('identityError');
        $this->assertSame($calls, $this->http->calls);
        $flow = $this->begin(link: true);
        DB::table('identity_flows')->where('state_hash', hash('sha256', $flow['state']))->update(['session_hash' => hash('sha256', 'another-session')]);
        $this->completeCallback($flow)->assertSessionHas('identityError');
        $this->assertSame($calls, $this->http->calls);
        $this->assertDatabaseCount('connected_identities', 1);
    }

    public function test_disabled_or_changed_provider_rejects_inflight_login_and_keeps_password_available(): void
    {
        $this->configure();
        $user = User::factory()->create();
        $this->connect($user);
        $flow = $this->begin();
        DB::table('identity_providers')->where('provider', 'google')->update(['enabled' => false]);
        $this->completeCallback($flow)->assertRedirect('/login');
        $this->get('/login')->assertInertia(fn (Assert $p) => $p->where('socialProviders', []));
        $this->assertSame(0, $this->http->calls);
        $this->configure();
        $flow = $this->begin();
        DB::table('identity_providers')->where('provider', 'google')->update(['version' => (string) Str::uuid()]);
        $this->completeCallback($flow)->assertRedirect('/login');
        $this->assertSame(0, $this->http->calls);
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/chat');
        $this->assertAuthenticatedAs($user);
    }

    public function test_unlink_preserves_last_usable_method_ignores_foreign_ids_and_requires_recent_auth(): void
    {
        $this->configure();
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->connect($user);
        $this->connect($other, 'google', 'other-subject');
        DB::table('users')->where('id', $user->id)->update(['password' => '']);
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->delete('/settings/connected-accounts/google')->assertSessionHas('identityError');
        $this->assertDatabaseCount('connected_identities', 2);
        $this->withSession(['auth.password_confirmed_at' => 0])->deleteJson('/settings/connected-accounts/google')->assertStatus(423);
        $this->assertDatabaseHas('connected_identities', ['user_id' => $other->id, 'subject' => 'other-subject']);
        $this->connect($user, 'github');
        $this->withSession(['auth.password_confirmed_at' => time()])->delete('/settings/connected-accounts/google', ['user_id' => $other->id])->assertSessionHas('identityError');
        $this->assertDatabaseCount('connected_identities', 3); // Disabled GitHub is not a fallback.
        $this->configure('github');
        $this->delete('/settings/connected-accounts/google', ['user_id' => $other->id])->assertRedirect('/settings/connected-accounts');
        $this->assertDatabaseMissing('connected_identities', ['user_id' => $user->id, 'provider' => 'google']);
        $this->assertDatabaseHas('connected_identities', ['user_id' => $other->id, 'subject' => 'other-subject']);
    }

    public function test_link_requires_recent_confirmation_at_callback_and_provider_policy_is_rechecked_after_exchange(): void
    {
        $this->configure();
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $flow = $this->begin(link: true);
        $this->withSession(['auth.password_confirmed_at' => 0]);
        session()->save();
        $this->completeCallback($flow)->assertSessionHas('identityError');
        $this->assertSame(0, $this->http->calls);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        session()->save();
        $flow = $this->begin(link: true);
        $this->http->afterToken = fn () => DB::table('identity_providers')->where('provider', 'google')->update(['enabled' => false]);
        $this->completeCallback($flow)->assertSessionHas('identityError');
        $this->assertDatabaseCount('connected_identities', 0);
        $this->assertAuthenticatedAs($user); // Linking cannot switch the current session.
    }

    public function test_provider_does_not_verify_local_email_or_grant_workspace_access(): void
    {
        $this->configure();
        $user = User::factory()->unverified()->create();
        $this->connect($user);
        $flow = $this->begin();
        $this->completeCallback($flow)->assertRedirect('/chat');
        $this->assertNull($user->fresh()->email_verified_at);
        $this->get('/chat')->assertRedirect('/email/verify');
        $this->assertDatabaseCount('tenant_memberships', 0);
        $this->assertDatabaseCount('workspace_memberships', 0);
    }

    public function test_admin_configuration_is_encrypted_write_only_versioned_and_not_resource_authority(): void
    {
        $operator = User::factory()->withTwoFactor()->create(['is_operator' => true]);
        $this->actingAs($operator)->withSession(['auth.password_confirmed_at' => time()]);
        $version = DB::table('identity_providers')->where('provider', 'google')->value('version');
        $this->put('/operator/authentication/google', ['enabled' => true, 'client_id' => 'synthetic-client', 'client_secret' => 'synthetic-write-only-secret', 'version' => $version])->assertRedirect();
        $row = DB::table('identity_providers')->where('provider', 'google')->first();
        $this->assertNotSame('synthetic-write-only-secret', $row->client_secret);
        $this->assertSame('synthetic-write-only-secret', Crypt::decryptString($row->client_secret));
        $this->get('/operator/authentication')->assertOk()->assertDontSee('synthetic-write-only-secret')->assertInertia(fn (Assert $p) => $p->where('providers.0.secret_saved', true)->where('providers.0.callbacks.0.url', 'http://localhost:8081/auth/google/callback')->where('providers.0.callbacks.1.url', 'https://app.aiblue.dev/auth/google/callback')->where('providers.0.callbacks.1.planned', true));
        $this->put('/operator/authentication/google', ['enabled' => false, 'client_id' => 'synthetic-client', 'client_secret' => '', 'version' => $row->version])->assertRedirect();
        $this->assertSame($row->client_secret, DB::table('identity_providers')->where('provider', 'google')->value('client_secret'));
        $this->put('/operator/authentication/google', ['enabled' => true, 'client_id' => 'synthetic-client', 'version' => $version])->assertSessionHasErrors('version');
        $this->put('/operator/authentication/github', ['enabled' => true, 'client_id' => '', 'client_secret' => 'NO-FLASH\nSECRET'])->assertSessionHasErrors()->assertSessionMissing('_old_input.client_secret');
        $this->assertDatabaseCount('tenant_memberships', 0);
        $this->assertDatabaseCount('workspace_memberships', 0);
    }

    public function test_administration_boundaries_and_trusted_origins(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member)->get('/operator/authentication')->assertForbidden();
        $this->put('/operator/authentication/google', ['enabled' => false])->assertForbidden();
        $operator = User::factory()->withTwoFactor()->create(['is_operator' => true]);
        $this->actingAs($operator)->withSession(['auth.password_confirmed_at' => 0])->get('/operator/authentication')->assertRedirect('/user/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->configure();
        config(['identity.origin' => 'https://malicious.example']);
        $this->assertSame([], app(AuthenticationSettings::class)->available());
        $this->get('/operator/authentication')->assertOk(); // Metadata shows only trusted callback choices.
    }

    public function test_suspended_linked_accounts_cannot_complete_google_or_github_sign_in(): void
    {
        foreach (['google', 'github'] as $provider) {
            $this->configure($provider);
            $u = User::factory()->create(['account_status' => 'suspended']);
            $this->connect($u, $provider);
            $flow = $this->begin($provider);
            $this->completeCallback($flow, $provider)->assertRedirect('/login');
            $this->assertGuest();
            $this->assertNull(session('login.id'));
            $this->assertDatabaseHas('connected_identities', ['provider' => $provider, 'user_id' => $u->id]);
        }
    }
}

/** Real Socialite protocols and JWT verification; only HTTP is simulated. */
class SimulatedIdentityHttp extends IdentityProviderFactory
{
    public int $calls = 0;

    public string $fault = '';

    public array $tokenFields = [];

    public ?\Closure $afterToken = null;

    private string $pem = '';

    private array $jwks;

    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $this->pem);
        $rsa = openssl_pkey_get_details($key)['rsa'];
        $b64 = fn ($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $this->jwks = ['keys' => [['kty' => 'RSA', 'kid' => 'synthetic-key', 'alg' => 'RS256', 'use' => 'sig', 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e'])]]];
    }

    public function make(string $provider, Request $request, array $configuration): AbstractProvider
    {
        $driver = parent::make($provider, $request, $configuration);

        return $driver->setHttpClient(new Client(['handler' => function ($http) use ($request) {
            $this->calls++;
            $url = (string) $http->getUri();
            if ($this->fault === 'http') {
                throw new \RuntimeException('SYNTHETIC PRIVATE TRANSPORT BODY MUST NOT ESCAPE');
            }
            if (str_contains($url, '/certs')) {
                $data = $this->jwks;
            } elseif (str_contains($url, 'token')) {
                parse_str((string) $http->getBody(), $this->tokenFields);
                $claims = ['sub' => 'stable-subject', 'iss' => 'https://accounts.google.com', 'aud' => 'synthetic-client', 'iat' => time(), 'exp' => time() + 300, 'nonce' => $request->session()->get('identity.nonce')];
                if (in_array($this->fault, ['nonce', 'aud', 'iss', 'azp'], true)) {
                    $claims[$this->fault] = 'wrong';
                }
                if ($this->fault === 'exp') {
                    $claims['exp'] = time() - 300;
                }
                $jwt = JWT::encode($claims, $this->pem, 'RS256', 'synthetic-key');
                if ($this->fault === 'signature') {
                    $parts = explode('.', $jwt);
                    $parts[2] = str_repeat('a', strlen($parts[2]));
                    $jwt = implode('.', $parts);
                }
                $data = ['access_token' => 'synthetic-identity-access-token', 'token_type' => 'Bearer', 'id_token' => $jwt, 'scope' => ''];
                if ($this->afterToken) {
                    ($this->afterToken)();
                }
            } elseif (str_contains($url, 'userinfo')) {
                $data = ['sub' => $this->fault === 'userinfo' ? 'wrong' : 'stable-subject', 'email' => 'same-email@example.test', 'name' => 'Synthetic identity'];
            } elseif ($url === 'https://api.github.com/user') {
                $data = ['id' => 'stable-subject', 'node_id' => 'synthetic', 'login' => 'changed-handle', 'avatar_url' => '', 'email' => 'same-email@example.test'];
            } else {
                throw new \RuntimeException('Unexpected identity HTTP endpoint');
            }

            return new FulfilledPromise(new Response(200, ['Content-Type' => 'application/json'], json_encode($data)));
        }]));
    }
}
