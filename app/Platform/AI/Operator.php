<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;

final class Operator
{
    public static function authorize(): void
    {
        app(TenantContext::class)->authorizeAdmin();
        $user = auth()->user();
        abort_unless($user?->is_operator && $user->two_factor_confirmed_at, 403);
        abort_unless(session('auth.password_confirmed_at', 0) >= time() - (int) config('auth.password_timeout', 10800), 403, 'recent_authentication_required');
    }
}
