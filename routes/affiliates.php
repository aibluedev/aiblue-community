<?php

use App\Http\Controllers\Settings\AffiliateController as Affiliates;
use App\Http\Middleware\RequireOperator;
use App\Http\Middleware\VerifyTenant;
use Illuminate\Support\Facades\Route;

Route::get('/r/{token}', [Affiliates::class, 'visit'])->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:30,1');
Route::get('/affiliation', [Affiliates::class, 'own'])->middleware(['auth', 'verified']);
$routes = function () {
    Route::get('/', [Affiliates::class, 'index']);
    Route::put('/settings', [Affiliates::class, 'configure']);
    Route::post('/programs', [Affiliates::class, 'create']);
    Route::put('/programs/{program}', [Affiliates::class, 'update'])->whereUuid('program');
    Route::post('/programs/{program}/rules', [Affiliates::class, 'rule'])->whereUuid('program');
    Route::post('/programs/{program}/affiliates', [Affiliates::class, 'affiliate'])->whereUuid('program');
    Route::put('/programs/{program}/affiliates/{affiliate}', [Affiliates::class, 'affiliate'])->whereUuid(['program', 'affiliate']);
    Route::post('/programs/{program}/links', [Affiliates::class, 'link'])->whereUuid('program');
    Route::put('/programs/{program}/links/{link}', [Affiliates::class, 'linkStatus'])->whereUuid(['program', 'link']);
    Route::post('/programs/{program}/commissions/{commission}', [Affiliates::class, 'transition'])->whereUuid(['program', 'commission']);
    // Explicitly synthetic admin fixture; no public or browser-authenticated paid-purchase ingress.
    Route::post('/programs/{program}/simulate', [Affiliates::class, 'simulate'])->whereUuid('program')->middleware('throttle:5,1');
};
Route::middleware(['auth', 'verified', RequireOperator::class, 'password.confirm'])->prefix('/operator/affiliates')->group($routes);
Route::middleware(['auth', 'verified', VerifyTenant::class, 'password.confirm'])->prefix('/tenants/{tenant}/workspaces/{workspace}/administration/affiliates')->group($routes);
