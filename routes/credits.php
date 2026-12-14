<?php

use App\Http\Controllers\Settings\CreditEconomicsController as Credits;
use App\Http\Middleware\RequireOperator;
use App\Http\Middleware\VerifyTenant;
use Illuminate\Support\Facades\Route;

Route::get('/settings/usage', [Credits::class, 'personal'])->middleware(['auth', 'verified'])->name('usage.personal');
Route::middleware(['auth', 'verified', RequireOperator::class, 'password.confirm'])->group(function () {
    Route::get('/operator/credit-economics', [Credits::class, 'configuration']);
    Route::post('/operator/credit-economics/rates', [Credits::class, 'rate']);
    Route::post('/operator/credit-economics/guided-rate', [Credits::class, 'guidedRate'])->middleware('throttle:10,1,operator-guided-rate:');
    Route::post('/operator/credit-economics/free-estimate', [Credits::class, 'estimate'])->middleware('throttle:90,1,operator-free-estimate:');
    Route::post('/operator/credit-economics/policies', [Credits::class, 'policy']);
});
Route::prefix('/tenants/{tenant}/workspaces/{workspace}/administration/credit-economics')->middleware(['auth', 'verified', VerifyTenant::class, RequireOperator::class, 'password.confirm'])->group(function () {
    Route::get('/', [Credits::class, 'report']);
    Route::put('/policy', [Credits::class, 'bind']);
    Route::post('/executions/{execution}/review', [Credits::class, 'review'])->whereUuid('execution')->middleware('throttle:10,1');
});
