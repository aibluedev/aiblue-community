<?php

use App\Http\Controllers\Platform\CommunityCommerceController;
use App\Http\Controllers\Platform\CommunityManualGrantController;
use App\Http\Controllers\Platform\CorePremiumRequestController;
use App\Http\Controllers\Settings\InstallationController;
use App\Http\Middleware\AccountAccess;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HandleLocale;
use App\Http\Middleware\PendingInstallation;
use App\Http\Middleware\RequireCurrentTerms;
use App\Http\Middleware\SocialMfaBoundary;
use App\Infrastructure\Logging\HttpFailureEvidence;
use App\Platform\Commerce\CorePremiumRequests;
use App\Platform\Commerce\ManualGrantFulfillment;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Public branding has no session and must never become a return URL.
            Route::get('/branding/{kind}/{digest}', [InstallationController::class, 'asset'])
                ->whereIn('kind', ['logo', 'favicon', 'onboarding-cover'])->where('digest', '[a-f0-9]{64}')->middleware(PendingInstallation::class);
            Route::get('/official-store/catalog/v1', [CommunityCommerceController::class, 'catalog'])->middleware('throttle:30,1,community-catalog:');
            Route::get(ManualGrantFulfillment::PATH, CommunityManualGrantController::class)->middleware('throttle:20,1,community-manual-fulfillment:');
            Route::get(ManualGrantFulfillment::PROOF_PATH, [CommunityManualGrantController::class, 'proof'])->middleware('throttle:12,1,community-manual-proof:');
            Route::post(CorePremiumRequests::PATH, [CorePremiumRequestController::class, 'receive'])->middleware('throttle:30,1,core-premium-request:');
            Route::post('/official-store/enrollment/v1', [CommunityCommerceController::class, 'enroll'])->middleware('throttle:6,1,community-enrollment:');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $documentRequest = fn (Request $request) => $request->is('install/initialize', 'tenants/*/workspaces/*/projects/*/documents*', 'tenants/*/workspaces/*/projects/*/instructions/*', 'tenants/*/workspaces/*/projects/*/advanced', 'tenants/*/workspaces/*/projects/*/settings', 'operator/legal/*', 'tenants/*/workspaces/*/packages');
        $middleware->trimStrings(except: [$documentRequest]);
        $middleware->convertEmptyStringsToNull(except: [$documentRequest]);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(prepend: [PendingInstallation::class], append: [
            AccountAccess::class,
            SocialMfaBoundary::class,
            HandleLocale::class,
            RequireCurrentTerms::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (Throwable $error): void {
            if (app()->runningInConsole() && ! request()->route()) {
                return;
            }
            $request = request();
            $evidence = HttpFailureEvidence::capture($error, $request);
            Log::error('HTTP failure; metadata only.', ['safe_http_failure' => $evidence]);
        });
        $exceptions->render(function (Throwable $error, Request $request) {
            if (! $request->expectsJson() || $error instanceof HttpExceptionInterface || $error instanceof ValidationException || $error instanceof AuthenticationException || $error instanceof AuthorizationException) {
                return null;
            }

            return response()->json(['message' => 'request_failed', 'request_id' => $request->attributes->get('safe_failure_id')], 500);
        });
        $exceptions->dontFlash(['api_key', 'webhook_secret', 'client_secret', 'usage_receipt', 'ownership_proof', 'mail_password', 'mail_username', 'password', 'password_confirmation']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
