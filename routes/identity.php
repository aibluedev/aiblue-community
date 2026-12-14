<?php

use App\Http\Controllers\Settings\RegistrationController;
use App\Http\Controllers\Settings\SocialAuthenticationController;
use App\Http\Middleware\RequireOperator;
use Illuminate\Support\Facades\Route;

Route::post('/auth/{provider}/redirect', [SocialAuthenticationController::class, 'begin'])->whereIn('provider', ['google', 'github'])->middleware(['guest', 'throttle:10,1,identity-start:']);
Route::middleware('guest')->group(function () {
    Route::post('/auth/{provider}/register', [SocialAuthenticationController::class, 'begin'])->whereIn('provider', ['google', 'github'])
        ->middleware('throttle:10,1,identity-start:')->name('social-register.begin');
    Route::get('/register/complete', [RegistrationController::class, 'complete']);
    Route::post('/register/complete', [RegistrationController::class, 'storeSocial'])->middleware('throttle:5,1');
});
Route::get('/auth/{provider}/callback', [SocialAuthenticationController::class, 'callback'])->whereIn('provider', ['google', 'github'])->middleware('throttle:20,1,identity-callback:');
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/settings/connected-accounts', [SocialAuthenticationController::class, 'accounts'])->name('connected-accounts');
    Route::post('/settings/connected-accounts/{provider}', [SocialAuthenticationController::class, 'begin'])->whereIn('provider', ['google', 'github'])->middleware(['password.confirm', 'throttle:10,1']);
    Route::delete('/settings/connected-accounts/{provider}', [SocialAuthenticationController::class, 'unlink'])->whereIn('provider', ['google', 'github'])->middleware(['password.confirm', 'throttle:10,1']);
    Route::middleware([RequireOperator::class, 'password.confirm'])->group(function () {
        Route::get('/operator/authentication', [SocialAuthenticationController::class, 'configuration']);
        Route::put('/operator/authentication/{provider}', [SocialAuthenticationController::class, 'save'])->whereIn('provider', ['google', 'github'])->middleware('throttle:10,1');
    });
});
