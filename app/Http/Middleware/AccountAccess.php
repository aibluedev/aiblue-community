<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class AccountAccess
{
    public function handle(Request $request, Closure $next): mixed
    {
        $challenged = $request->is('two-factor-challenge') ? User::find((int) $request->session()->get('login.id', 0)) : null;
        $user = $request->user() ?? $challenged;
        if ($user && ! $user->isActive()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            if ($request->expectsJson()) {
                return response()->json(['message' => 'account_access_unavailable'], 403);
            }

            return redirect('/login')->with('identityError', 'This account is suspended or awaiting approval. Contact your administrator. Your data has not been deleted.');
        }

        return $next($request);
    }
}
