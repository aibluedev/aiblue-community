<?php

namespace App\Http\Middleware;

use App\Platform\AI\Projects;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** Independent bounded buckets after verified tenant/project context. */
final class ConnectorRateLimits
{
    public function handle(Request $request, Closure $next, string $kind): mixed
    {
        $limits = ['read' => 30, 'oauth' => 10, 'action' => 20];
        abort_unless(isset($limits[$kind]), 403);
        $context = app(TenantContext::class);
        $w = (string) $request->route('workspace');
        $p = (string) $request->route('project');
        app(Projects::class)->assertActive($w, $p);
        $key = 'connector:'.$kind.':'.hash('sha256', implode('|', [$context->tenantId(), $w, $p, (string) $context->userId()]));
        if (RateLimiter::tooManyAttempts($key, $limits[$kind])) {
            return response()->json(['message' => 'connector_rate_limited'], 429)->header('Retry-After', (string) RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 60);

        return $next($request);
    }
}
