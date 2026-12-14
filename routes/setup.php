<?php

use App\Http\Controllers\Installation\SetupController;
use App\Http\Middleware\AccountAccess;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HandleLocale;
use App\Http\Middleware\InstallerHeaders;
use App\Http\Middleware\RequireCurrentTerms;
use App\Http\Middleware\SocialMfaBoundary;
use Illuminate\Support\Facades\Route;

// Retains standard encrypted cookies, server sessions, CSRF and throttling. No database-dependent UI props.
Route::prefix('/install')->middleware(InstallerHeaders::class)->withoutMiddleware([AccountAccess::class, SocialMfaBoundary::class, HandleLocale::class, RequireCurrentTerms::class, HandleInertiaRequests::class])->group(function () {
    Route::get('/', [SetupController::class, 'show'])->middleware('throttle:installation-read');
    Route::post('/locale', [SetupController::class, 'locale'])->middleware('throttle:installation-locale');
    Route::post('/claim', [SetupController::class, 'claim'])->middleware('throttle:installation-claim');
    Route::post('/initialize', [SetupController::class, 'initialize'])->middleware('throttle:installation-initialize');
    Route::get('/complete', [SetupController::class, 'complete'])->middleware('throttle:installation-read');
});
