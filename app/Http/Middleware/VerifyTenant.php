<?php

namespace App\Http\Middleware;

use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;

final class VerifyTenant
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->user();
        abort_unless($user !== null, 401);

        if ($user->public_chat_workspace_id === (string) $request->route('workspace') && ! $user->hasEnabledTwoFactorAuthentication()) {
            if ($request->expectsJson()) {
                abort(403, 'public_chat_mfa_required');
            }

            return redirect('/settings/security');
        }

        return app(TenantContext::class)->run($user->id, (string) $request->route('tenant'), fn () => $next($request));
    }
}
