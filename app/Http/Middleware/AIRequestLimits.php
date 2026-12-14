<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Independent actor/workspace/action buckets; status traffic never consumes paid-submission capacity. */
final class AIRequestLimits
{
    public function handle(Request $r, Closure $next, string $bucket = 'read'): Response
    {
        $limits = ['read' => 180, 'status' => 180, 'replay' => 180, 'submit' => 20, 'upload' => 10, 'control' => 30, 'admin' => 20, 'document_read' => 180, 'document_write' => 120, 'document_upload' => 10, 'instruction_write' => 120];
        $key = 'ai-http:'.$r->user()->id.':'.$r->route('tenant').':'.$r->route('workspace').':'.$bucket;
        if (RateLimiter::tooManyAttempts($key, $limits[$bucket])) {
            $retry = RateLimiter::availableIn($key);

            return response()->json(['message' => 'application_rate_limit', 'scope' => $bucket, 'retry_after' => $retry, 'request_id' => (string) Str::uuid()], 429)->header('Retry-After', (string) $retry)->header('Cache-Control', 'no-store');
        }
        RateLimiter::hit($key, 60);

        return $next($r);
    }
}
