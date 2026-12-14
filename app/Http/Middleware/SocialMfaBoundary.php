<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Applies only to social first-factor continuations; password Fortify flows are unchanged. */
final class SocialMfaBoundary
{
    public function handle(Request $request, Closure $next): mixed
    {
        if ($request->isMethod('post') && $request->is('login')) {
            $request->session()->forget(['identity.mfa', 'identity.mfa_binding', 'state', 'code_verifier', 'identity.nonce', 'login.id', 'login.remember']);
        }
        if ($request->isMethod('post') && $request->is('two-factor-challenge') && $request->session()->get('identity.mfa')) {
            $binding = $request->session()->get('identity.mfa_binding');
            $valid = is_array($binding) && isset($binding['provider'], $binding['version'], $binding['subject'], $binding['user_id']) && ($binding['expires_at'] ?? 0) > time()
                && $binding['user_id'] === $request->session()->get('login.id')
                && DB::table('identity_providers')->where('provider', $binding['provider'])->where('version', $binding['version'])->where('enabled', true)->exists()
                && DB::table('connected_identities')->where('provider', $binding['provider'])->where('subject', $binding['subject'])->where('user_id', $binding['user_id'])->exists();
            if (! $valid) {
                $request->session()->forget(['identity.mfa', 'identity.mfa_binding', 'login.id', 'login.remember']);

                return redirect('/login')->with('identityError', 'This sign-in request expired or was already used. Start again.');
            }
        }

        return $next($request);
    }
}
