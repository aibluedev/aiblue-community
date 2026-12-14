<?php

use App\Http\Controllers\AI\MemoryController;
use App\Http\Controllers\Platform\CommunityCommerceController;
use App\Http\Controllers\Platform\CorePremiumRequestController;
use App\Http\Controllers\Settings\AppearanceController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\UpdatesController;
use App\Http\Middleware\RequireOperator;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('settings/profile/avatar', [ProfileController::class, 'avatar'])
        ->middleware('throttle:12,1')->name('profile.avatar.update');
    Route::get('settings/profile/avatar/{digest}', [ProfileController::class, 'avatarImage'])
        ->where('digest', '[a-f0-9]{64}')->name('profile.avatar.show');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('settings/memory', [MemoryController::class, 'index'])->name('memory.index');
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/appearance')->name('appearance.edit');
    Route::patch('settings/appearance/chat-text-size', [AppearanceController::class, 'update'])
        ->middleware('throttle:30,1')->name('appearance.chat-text-size');
    Route::post('settings/extensions/commerce-enrollment', [CommunityCommerceController::class, 'startEnrollment'])
        ->middleware([RequireOperator::class, RequirePassword::class, 'throttle:6,1'])
        ->name('community-commerce.enrollment');
});

Route::middleware(['auth', 'verified', RequireOperator::class])->prefix('settings/updates')->group(function () {
    Route::get('/', [UpdatesController::class, 'index'])->name('updates.index');
    Route::get('/authorize', fn () => redirect()->route('updates.index'))
        ->middleware(RequirePassword::class);
    Route::post('/check', [UpdatesController::class, 'check'])
        ->middleware('throttle:6,1')->name('updates.check');
    Route::post('/preview-update', [UpdatesController::class, 'preview'])
        ->middleware([RequirePassword::class, 'throttle:6,1'])->name('updates.preview');
    Route::post('/freeze-preview', [UpdatesController::class, 'freeze'])
        ->middleware([RequirePassword::class, 'throttle:6,1'])->name('updates.freeze');
    Route::post('/apply-preview', [UpdatesController::class, 'applyPreview'])
        ->middleware([RequirePassword::class, 'throttle:6,1'])->name('updates.apply-preview');
    Route::post('/{action}', [UpdatesController::class, 'change'])
        ->whereIn('action', ['download', 'apply', 'request-recovery'])
        ->middleware([RequirePassword::class, 'throttle:6,1'])
        ->name('updates.change');
});

Route::middleware(['auth', 'verified', RequireOperator::class, 'password.confirm', 'throttle:30,1,core-request-review:'])
    ->prefix('official-store/administration/core-premium-requests')->group(function () {
        Route::get('/', [CorePremiumRequestController::class, 'index']);
        Route::post('/{id}', [CorePremiumRequestController::class, 'decide'])->whereUuid('id');
    });
