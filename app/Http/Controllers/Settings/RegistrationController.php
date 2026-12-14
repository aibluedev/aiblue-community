<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Identity\PublicChatOnboarding;
use App\Platform\Identity\RegistrationPolicy;
use App\Platform\Identity\SocialAuthentication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class RegistrationController extends Controller
{
    public function show(Request $request, RegistrationPolicy $policy, AuthenticationSettings $settings): Response
    {
        abort_if($policy->mode() === 'invitation', 404);

        return Inertia::render('auth/register', [
            'publicChatOffer' => app(PublicChatOnboarding::class)->publicOffer(),
            'registrationMode' => $policy->mode(), 'socialProviders' => $settings->available(),
            'identityError' => $request->session()->get('identityError'),
        ]);
    }

    public function store(Request $request, RegistrationPolicy $policy): RedirectResponse
    {
        return $this->finish($request, $policy->register($request->all()));
    }

    public function complete(Request $request, RegistrationPolicy $policy, SocialAuthentication $social): Response|RedirectResponse
    {
        try {
            $pending = $social->pendingRegistration($request);
        } catch (HttpException) {
            return $this->expiredRegistration($request, $policy);
        }

        return Inertia::render('auth/register', [
            'publicChatOffer' => app(PublicChatOnboarding::class)->publicOffer(),
            'registrationMode' => $policy->mode(), 'completion' => ['name' => $pending['name'], 'email' => $pending['email']],
        ]);
    }

    public function storeSocial(Request $request, RegistrationPolicy $policy, SocialAuthentication $social): RedirectResponse
    {
        try {
            return $this->finish($request, $social->completeRegistration($request, $policy));
        } catch (HttpException) {
            return $this->expiredRegistration($request, $policy);
        }
    }

    private function expiredRegistration(Request $request, RegistrationPolicy $policy): RedirectResponse
    {
        $request->session()->forget('identity.registration');

        return redirect($policy->mode() === 'invitation' ? '/login' : '/register')
            ->with('identityError', 'This registration request is unavailable. Start again.');
    }

    private function finish(Request $request, User $user): RedirectResponse
    {
        $request->session()->forget(['identity.registration', 'auth.password_confirmed_at']);
        if (! $user->isActive()) {
            return redirect('/login')->with('status', 'Registration received. Await administrator approval. Workspace access requires an invitation.');
        }
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect('/email/verify');
    }
}
