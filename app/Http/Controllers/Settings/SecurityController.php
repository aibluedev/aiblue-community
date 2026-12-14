<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Platform\Identity\PublicChatOnboarding;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class SecurityController extends Controller
{
    /**
     * Show the user's security settings page.
     */
    public function edit(TwoFactorAuthenticationRequest $request): Response|RedirectResponse
    {
        $destination = $request->session()->get('operator.setup_destination');
        $pending = $request->user()->is_operator && is_array($destination) && ($destination['user_id'] ?? null) === $request->user()->id && is_string($destination['path'] ?? null) && preg_match('~\A/(?:operator(?:/|$)|tenants/[a-f0-9-]+/workspaces/[a-f0-9-]+/)~', $destination['path']);
        if ($pending && $request->user()->hasEnabledTwoFactorAuthentication()) {
            $request->session()->forget('operator.setup_destination');

            return redirect($destination['path']);
        }
        $props = [
            'operatorSetupPending' => (bool) $pending,
            'chatOnboardingPending' => $request->user()->public_chat_eligible
                && ($request->user()->public_chat_workspace_id !== null || app(PublicChatOnboarding::class)->status($request->user())['state'] !== 'access_required'),
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $request->ensureStateIsValid();

            $props['twoFactorEnabled'] = $request->user()->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        return Inertia::render('settings/security', $props);
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request): RedirectResponse
    {
        $request->user()->update([
            'password' => $request->password,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Password updated.')]);

        return back();
    }
}
