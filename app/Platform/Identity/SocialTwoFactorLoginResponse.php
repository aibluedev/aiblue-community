<?php

namespace App\Platform\Identity;

use Laravel\Fortify\Http\Responses\TwoFactorLoginResponse;

/** Keep social-login returns fixed even if guest navigation sets url.intended during MFA. */
final class SocialTwoFactorLoginResponse extends TwoFactorLoginResponse
{
    public function toResponse($request)
    {
        if ($request->session()->pull('identity.mfa')) {
            $request->session()->forget(['url.intended', 'auth.password_confirmed_at', 'identity.mfa_binding']);

            return $request->wantsJson() ? response()->json(null, 204) : redirect(app(AuthenticationSettings::class)->origin().'/chat');
        }

        return parent::toResponse($request);
    }
}
