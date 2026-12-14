<?php

use App\Http\Controllers\Settings\PublicChatOnboardingController;
use App\Http\Controllers\Settings\RegistrationController;
use App\Http\Controllers\Settings\UserCsvController as Csv;
use App\Http\Controllers\Settings\UserManagementController as Users;
use App\Http\Middleware\RequireOperator;
use App\Http\Middleware\VerifyTenant;
use Illuminate\Support\Facades\Route;

Route::get('/register', [RegistrationController::class, 'show'])->middleware('guest')->name('register');
Route::post('/register', [RegistrationController::class, 'store'])->middleware(['guest', 'throttle:5,1']);
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/chat/onboarding', [PublicChatOnboardingController::class, 'show']);
    Route::post('/chat/onboarding', [PublicChatOnboardingController::class, 'enroll'])->middleware('throttle:5,1');
});
Route::middleware(['auth', 'verified', RequireOperator::class, 'password.confirm'])->prefix('/operator')->group(function () {
    Route::get('/users', [Users::class, 'index']);
    Route::get('/users/csv', [Csv::class, 'index']);
    Route::get('/users/csv/template', [Csv::class, 'template']);
    Route::post('/users/csv/export', [Csv::class, 'export'])->middleware('throttle:5,1');
    Route::get('/users/csv/{operation}/download', [Csv::class, 'download'])->whereUuid('operation');
    Route::get('/users/{user}', [Users::class, 'show'])->whereNumber('user');
    Route::put('/users/{user}/profile', [Users::class, 'profile'])->whereNumber('user');
    Route::put('/users/{user}/status', [Users::class, 'status'])->whereNumber('user');
    Route::put('/users/{user}/access', [Users::class, 'access'])->whereNumber('user');
    Route::post('/users/{user}/entitlement', [Users::class, 'entitlement'])->whereNumber('user')->middleware('throttle:10,1');
    Route::post('/users/invitations', [Users::class, 'invite'])->middleware('throttle:10,1');
    Route::get('/user-policy', [Users::class, 'policy']);
    Route::put('/user-policy', [Users::class, 'savePolicy']);
    Route::put('/user-policy/public-chat', [PublicChatOnboardingController::class, 'configure'])->middleware('throttle:10,1');
    Route::post('/profile-fields', [Users::class, 'saveField']);
    Route::get('/plans', [Users::class, 'plans']);
    Route::post('/plans', [Users::class, 'savePlan']);
});
Route::middleware(['auth', 'verified', VerifyTenant::class])->prefix('/tenants/{tenant}/workspaces/{workspace}/administration/users')->group(function () {
    Route::get('/', [Users::class, 'index']);
    Route::get('/csv', [Csv::class, 'index']);
    Route::get('/csv/template', [Csv::class, 'template']);
    Route::post('/csv/preview', [Csv::class, 'preview'])->middleware(['password.confirm', 'throttle:5,1']);
    Route::post('/csv/{operation}/confirm', [Csv::class, 'confirm'])->whereUuid('operation')->middleware(['password.confirm', 'throttle:5,1']);
    Route::post('/csv/export', [Csv::class, 'export'])->middleware(['password.confirm', 'throttle:5,1']);
    Route::get('/csv/{operation}/download', [Csv::class, 'download'])->whereUuid('operation')->middleware('password.confirm');
    Route::get('/{user}', [Users::class, 'show'])->whereNumber('user');
    Route::put('/{user}/access', [Users::class, 'access'])->whereNumber('user')->middleware('password.confirm');
    Route::post('/invitations', [Users::class, 'invite'])->middleware(['password.confirm', 'throttle:10,1']);
});
