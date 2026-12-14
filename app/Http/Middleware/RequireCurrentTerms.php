<?php

namespace App\Http\Middleware;

use App\Platform\Privacy\TermsAcceptance;
use Closure;
use Illuminate\Http\Request;

/** No login/recovery loop: read access and privacy/security controls remain available. */
final class RequireCurrentTerms
{
    public function handle(Request $request, Closure $next): mixed
    {
        if ($request->user() && ! $request->isMethodSafe() && ! $request->is('logout', 'login', 'two-factor-challenge', 'auth/*', 'user/*', 'email/*', 'settings/*', 'privacy/*', 'operator/legal*', 'locale') && app(TermsAcceptance::class)->pending($request->user())) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'terms_acceptance_required', 'url' => '/settings/privacy'], 428);
            }

            return redirect('/settings/privacy')->with('status', 'Review the current Terms before continuing this action. Your account remains accessible.');
        }

        $response = $next($request);
        if ($request->is('privacy/*', 'legal/*', 'settings/privacy*', 'operator/legal*')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
