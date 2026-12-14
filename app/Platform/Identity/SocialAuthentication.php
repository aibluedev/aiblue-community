<?php

namespace App\Platform\Identity;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Symfony\Component\HttpFoundation\RedirectResponse;

final class SocialAuthentication
{
    public function __construct(private AuthenticationSettings $settings, private IdentityProviderFactory $factory) {}

    public function begin(Request $request, string $provider, bool $link, bool $register = false): RedirectResponse
    {
        abort_if($link && $register, 403);
        if ($register) {
            abort_if(app(RegistrationPolicy::class)->mode() === 'invitation', 404, 'identity_registration_unavailable');
        }
        if ($link) {
            abort_unless($request->user() !== null, 403);
            AuthenticationSettings::recent();
        } else {
            abort_if($request->user() !== null, 403);
        }
        $configuration = $this->settings->connection($provider);
        // A new start replaces the one in-flight flow in this session.
        $request->session()->forget(['state', 'code_verifier', 'identity.nonce', 'identity.mfa', 'identity.mfa_binding', 'identity.registration', 'identity.flow_purpose', 'login.id', 'login.remember']);
        $request->session()->regenerate(true);
        $driver = $this->factory->make($provider, $request, $configuration);
        if ($provider === 'google') {
            $request->session()->put('identity.nonce', $nonce = Str::random(64));
            $driver->with(['nonce' => $nonce, 'prompt' => 'select_account']);
        } else {
            $driver->with(['allow_signup' => 'false']);
        }
        $redirect = $driver->redirect();
        $request->session()->put('identity.flow_purpose', $link ? 'link' : ($register ? 'register' : 'login'));
        DB::table('identity_flows')->insert(['state_hash' => hash('sha256', $request->session()->get('state')), 'session_hash' => hash('sha256', $request->session()->getId()), 'provider' => $provider, 'configuration_version' => $configuration['version'], 'user_id' => $link ? $request->user()->id : null, 'expires_at' => now()->addMinutes(10)]);

        return $redirect;
    }

    public function callback(Request $request, string $provider): string
    {
        $purpose = $request->session()->get('identity.flow_purpose');
        abort_unless(in_array($purpose, ['login', 'link', 'register'], true)
            && ($purpose === 'link') === ($request->user() !== null), 422, 'identity_state_invalid');
        $expected = $request->session()->get('state');
        $state = $request->input('state');
        abort_unless(is_string($state) && is_string($expected) && hash_equals($expected, $state), 422, 'identity_state_invalid');
        $configuration = $this->settings->connection($provider);
        // Durable single-use claim commits BEFORE token exchange. No callback retry.
        $flow = DB::transaction(function () use ($request, $provider, $state, $configuration) {
            $flow = DB::table('identity_flows')->where('state_hash', hash('sha256', $state))->lockForUpdate()->first();
            abort_unless($flow && ! $flow->consumed_at && now()->lessThan($flow->expires_at)
                && $flow->provider === $provider && $flow->configuration_version === $configuration['version']
                && hash_equals($flow->session_hash, hash('sha256', $request->session()->getId()))
                && $flow->user_id === $request->user()?->id, 422, 'identity_state_invalid');
            if ($flow->user_id !== null) {
                AuthenticationSettings::recent();
            }
            DB::table('identity_flows')->where('state_hash', $flow->state_hash)->update(['consumed_at' => now()]);

            return $flow;
        });
        abort_if($request->has('error'), 422, 'identity_consent_denied');
        abort_unless(is_string($request->input('code')) && strlen($request->input('code')) <= 4096 && $request->filled('code') && is_string($request->session()->get('code_verifier')), 422, 'identity_state_invalid');
        $identity = $this->factory->make($provider, $request, $configuration)->user();
        $subject = (string) $identity->getId();
        abort_unless($subject !== '' && strlen($subject) <= 255 && ! preg_match('/[\x00-\x20]/', $subject), 422);
        if ($purpose === 'register') {
            abort_if(app(RegistrationPolicy::class)->mode() === 'invitation', 404, 'identity_registration_unavailable');
            /** @var \Laravel\Socialite\Two\User $identity Both configured OAuth2 drivers return this implementation. */
            $raw = $identity->getRaw();
            $email = $provider === 'google' && ($raw['email_verified'] ?? false) === true
                && is_string($raw['email'] ?? null) && strlen($raw['email']) <= 255 && filter_var($raw['email'], FILTER_VALIDATE_EMAIL)
                ? strtolower($raw['email']) : null;
            abort_if(DB::table('connected_identities')->where(compact('provider', 'subject'))->exists()
                || ($email !== null && User::where('email', $email)->exists()), 422, 'identity_registration_collision');
            $name = $identity->getName();
            $request->session()->regenerate(true);
            $request->session()->put('identity.registration', [
                'provider' => $provider, 'subject' => $subject, 'version' => $configuration['version'],
                'name' => is_string($name) ? mb_substr($name, 0, 255) : '', 'email' => $email,
                'session_hash' => hash('sha256', $request->session()->getId()), 'expires_at' => time() + 600,
            ]);

            return '/register/complete';
        }
        // No access/refresh/ID token or remote email/profile is persisted.
        $user = DB::transaction(function () use ($provider, $configuration, $subject, $flow) {
            $current = DB::table('identity_providers')->where('provider', $provider)->lockForUpdate()->firstOrFail();
            abort_unless($current->enabled && $current->version === $configuration['version'], 422, 'identity_provider_unavailable');
            $connected = DB::table('connected_identities')->where('provider', $provider)->where('subject', $subject)->first();
            if ($flow->user_id !== null) {
                $user = User::whereKey($flow->user_id)->lockForUpdate()->firstOrFail();
                abort_unless($user->isActive(), 422, 'account_access_unavailable');
                abort_if($connected && $connected->user_id !== $user->id, 422, 'identity_already_connected');
                $existing = DB::table('connected_identities')->where('user_id', $user->id)->where('provider', $provider)->first();
                abort_if($existing && $existing->subject !== $subject, 422, 'identity_already_connected');
                DB::table('connected_identities')->insertOrIgnore(['user_id' => $user->id, 'provider' => $provider, 'subject' => $subject, 'created_at' => now(), 'updated_at' => now()]);
                // Re-read after unique-constraint races: never silently claim another user's identity.
                abort_unless(DB::table('connected_identities')->where('user_id', $user->id)->where('provider', $provider)->where('subject', $subject)->exists(), 422, 'identity_already_connected');

                return $user;
            }
            abort_unless($connected !== null, 422, 'identity_not_connected');

            return User::whereKey($connected->user_id)->firstOrFail();
        });
        abort_unless($user->isActive(), 422, 'account_access_unavailable');
        if ($flow->user_id !== null) {
            return '/settings/connected-accounts';
        }
        // A provider is a first factor, never password confirmation or an MFA bypass.
        $request->session()->forget(['auth.password_confirmed_at', 'url.intended', 'login.id', 'login.remember']);
        $request->session()->regenerate(true);
        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put(['login.id' => $user->id, 'login.remember' => false, 'identity.mfa' => true, 'identity.mfa_binding' => ['provider' => $provider, 'subject' => $subject, 'user_id' => $user->id, 'version' => $configuration['version'], 'expires_at' => time() + 600]]);
            TwoFactorAuthenticationChallenged::dispatch($user);

            return '/two-factor-challenge';
        }
        Auth::guard('web')->login($user, false);
        $request->session()->regenerateToken();

        return '/chat';
    }

    /**
     * @return array<string, mixed>
     */
    public function pendingRegistration(Request $request): array
    {
        $pending = $request->session()->get('identity.registration');
        abort_unless(is_array($pending) && $pending['expires_at'] > time()
            && hash_equals($pending['session_hash'], hash('sha256', $request->session()->getId())),
            422, 'identity_state_invalid');
        abort_if(app(RegistrationPolicy::class)->mode() === 'invitation', 404, 'identity_registration_unavailable');

        return $pending;
    }

    public function completeRegistration(Request $request, RegistrationPolicy $policy): User
    {
        $pending = $this->pendingRegistration($request);
        $user = $policy->register($request->all(), function (User $user) use ($pending) {
            $provider = $pending['provider'];
            $subject = $pending['subject'];
            $current = DB::table('identity_providers')->where('provider', $provider)->lockForUpdate()->firstOrFail();
            abort_unless($current->enabled && $current->version === $pending['version'], 422, 'identity_provider_unavailable');
            if (($pending['email'] !== null && User::where('email', $pending['email'])->whereKeyNot($user->id)->exists())
                || DB::table('connected_identities')->insertOrIgnore([
                    'user_id' => $user->id, 'provider' => $provider, 'subject' => $subject, 'created_at' => now(), 'updated_at' => now(),
                ]) !== 1) {
                throw ValidationException::withMessages(['email' => __('Sign in to your existing account and connect this provider in Settings.')]);
            }
        });
        $request->session()->forget('identity.registration');

        return $user;
    }

    /** @return list<array<string,mixed>> */
    public function accounts(User $user): array
    {
        $available = $this->settings->available();
        $connected = DB::table('connected_identities')->where('user_id', $user->id)->pluck('provider')->all();

        return array_map(fn ($provider) => ['provider' => $provider, 'available' => in_array($provider, $available, true), 'connected' => in_array($provider, $connected, true)], AuthenticationSettings::PROVIDERS);
    }

    public function unlink(User $user, string $provider): void
    {
        AuthenticationSettings::recent();
        abort_unless(in_array($provider, AuthenticationSettings::PROVIDERS, true), 404);
        DB::transaction(function () use ($user, $provider) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $other = DB::table('connected_identities')->where('user_id', $user->id)->where('provider', '<>', $provider)->whereIn('provider', $this->settings->available())->exists();
            abort_unless((string) $locked->getAuthPassword() !== '' || $other, 422, 'identity_last_method');
            DB::table('connected_identities')->where('user_id', $user->id)->where('provider', $provider)->delete();
        });
    }
}
