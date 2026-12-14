<?php

use App\Http\Controllers\ConnectorController;
use App\Http\Middleware\ConnectorRateLimits;
use App\Http\Middleware\VerifyTenant;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'verified', VerifyTenant::class])->prefix('/tenants/{tenant}/workspaces/{workspace}/projects/{project}/connectors')->whereUuid(['tenant', 'workspace', 'project'])->group(function () {
    Route::get('/', [ConnectorController::class, 'index'])->middleware(ConnectorRateLimits::class.':read');
    Route::get('/oauth/{provider}/callback', [ConnectorController::class, 'callback'])->middleware(ConnectorRateLimits::class.':oauth');
    Route::middleware(['password.confirm'])->group(function () {
        Route::post('/customer-tool-plans', [ConnectorController::class, 'changeToolPlans'])->middleware(ConnectorRateLimits::class.':action');
        Route::post('/oauth/{provider}', [ConnectorController::class, 'begin'])->middleware(ConnectorRateLimits::class.':oauth');
        Route::post('/accounts/{account}', [ConnectorController::class, 'action'])->whereUuid('account')->middleware(ConnectorRateLimits::class.':action');
    });
});
