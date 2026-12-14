<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Identity\SocialAuthentication;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class SocialAuthenticationController extends Controller
{
    public function begin(Request $request, string $provider, SocialAuthentication $social): mixed
    {
        try {
            $redirect = $social->begin($request, $provider, $request->is('settings/*'), $request->routeIs('social-register.begin'));

            return $request->header('X-Inertia') ? Inertia::location($redirect->getTargetUrl()) : $redirect;
        } catch (HttpException $error) {
            return $this->failure($request, $error->getMessage());
        } catch (\Throwable) {
            return $this->failure($request, 'identity_provider_unavailable');
        }
    }

    public function callback(Request $request, string $provider, SocialAuthentication $social): mixed
    {
        try {
            $destination = $social->callback($request, $provider);

            return redirect(app(AuthenticationSettings::class)->origin().$destination)->with('status', $destination === '/settings/connected-accounts' ? 'Account connected.' : null)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        } catch (\Throwable $e) {
            return $this->failure($request, $e->getMessage());
        } finally {
            $request->session()->forget(['state', 'code_verifier', 'identity.nonce', 'identity.flow_purpose']);
        }
    }

    private function failure(Request $request, string $code): mixed
    {
        $message = match ($code) {
            'identity_provider_unavailable' => 'This sign-in provider is unavailable. Use your password or contact the administrator.',
            'identity_state_invalid' => 'This sign-in request expired or was already used. Start again.',
            'identity_consent_denied' => 'Authorization was cancelled. Your password login is still available.',
            'identity_registration_collision' => 'Sign in to your existing account and connect this provider in Settings.',
            'identity_registration_unavailable' => 'Registration is unavailable. Contact your administrator.',
            'identity_not_connected' => 'This provider account is not connected. To set up a new account, use Create account if available. To connect an existing account, sign in first and open Settings.',
            'identity_already_connected' => 'This identity is already connected. Disconnect your current identity first or use another provider account.',
            default => 'Provider authentication failed. No account was changed. Try starting again or use your password.',
        };

        $isRegistration = $request->routeIs('social-register.begin') || $request->session()->get('identity.flow_purpose') === 'register';
        $path = $request->user() ? '/settings/connected-accounts' : ($isRegistration && $code !== 'identity_registration_unavailable' ? '/register' : '/login');

        return redirect($path)->setTargetUrl($path)->with('identityError', $message)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function accounts(Request $request, SocialAuthentication $social): mixed
    {
        return Inertia::render('settings/connected-accounts', ['accounts' => $social->accounts($request->user()), 'identityError' => $request->session()->get('identityError')]);
    }

    public function unlink(Request $request, string $provider, SocialAuthentication $social): mixed
    {
        try {
            $social->unlink($request->user(), $provider);

            return redirect('/settings/connected-accounts')->with('status', 'Account disconnected.');
        } catch (\Throwable) {
            return redirect('/settings/connected-accounts')->with('identityError', 'Keep at least one usable sign-in method. Confirm your password before making account changes.');
        }
    }

    public function configuration(AuthenticationSettings $settings): mixed
    {
        return Inertia::render('platform/authentication', ['providers' => $settings->metadata()]);
    }

    public function save(Request $request, string $provider, AuthenticationSettings $settings): mixed
    {
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'client_id' => ['nullable', 'string', 'max:255', 'regex:/\A[^\x00-\x20]*\z/'], 'client_secret' => ['nullable', 'string', 'max:4096', 'regex:/\A[^\x00-\x20]*\z/'], 'version' => ['nullable', 'uuid']]);
        $settings->save($provider, $data);

        return redirect('/operator/authentication')->with('status', 'Authentication configuration saved.');
    }
}
