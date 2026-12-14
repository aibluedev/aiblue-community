<?php

namespace App\Http\Middleware;

use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;

final class RequireOperator
{
    public function handle(Request $request, Closure $next): mixed
    {
        abort_unless($request->user()?->is_operator, 403);
        if ($request->route('tenant')) {
            app(TenantContext::class)->authorizeAdmin();
        }
        if (! $request->user()->two_factor_confirmed_at) {
            if ($request->isMethod('GET')) {
                $request->session()->put('operator.setup_destination', ['user_id' => $request->user()->id, 'path' => $request->getPathInfo()]);
            }

            return redirect('/settings/security');
        }

        return $next($request);
    }
}
