<?php

namespace App\Platform\Identity;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Responses\PasswordConfirmedResponse;
use Symfony\Component\HttpFoundation\Response;

final class PasswordConfirmationResponse extends PasswordConfirmedResponse
{
    public function toResponse($request): Response
    {
        $response = parent::toResponse($request);
        if (! $response instanceof RedirectResponse) {
            return $response;
        }

        $url = $response->getTargetUrl();
        // Sessions from before the branding route became stateless can still hold an asset URL.
        if (preg_match('~\A/branding/(logo|favicon)/[a-f0-9]{64}\z~', (string) parse_url($url, PHP_URL_PATH))) {
            $response = redirect(Fortify::redirects('password-confirmation'));
        }

        return $request->header('X-Inertia') ? Inertia::location($response) : $response;
    }
}
