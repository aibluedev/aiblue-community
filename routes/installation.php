<?php

use App\Http\Controllers\Settings\ExtensionsController;
use App\Http\Controllers\Settings\InstallationController;
use App\Http\Controllers\Settings\OfficialModuleController;
use App\Http\Controllers\Settings\TenantBillingPurchaseController;
use App\Http\Controllers\Settings\TenantModuleAssignmentController;
use App\Http\Middleware\RequireOperator;
use App\Http\Middleware\VerifyTenant;
use Illuminate\Support\Facades\Route;

Route::get('/extensions', [ExtensionsController::class, 'index'])->middleware(['auth', 'verified']);
Route::post('/tenants/{tenant}/extensions/hosted-pro', [ExtensionsController::class, 'changeHostedPro'])->whereUuid('tenant')->middleware(['auth', 'verified', VerifyTenant::class, 'password.confirm', 'throttle:20,1']);
Route::post('/tenants/{tenant}/workspaces/{workspace}/extensions/core-license/{plan}/{order}', [ExtensionsController::class, 'claimCoreLicense'])->whereUuid(['tenant', 'workspace', 'order'])->where('plan', 'core\\.(basic|plus)')->middleware(['auth', 'verified', VerifyTenant::class, RequireOperator::class, 'password.confirm', 'throttle:10,1']);
Route::post('/tenants/{tenant}/workspaces/{workspace}/projects/{project}/extensions/module-license/{product}/{order}', [ExtensionsController::class, 'claimModuleLicense'])->whereUuid(['tenant', 'workspace', 'project', 'order'])->middleware(['auth', 'verified', VerifyTenant::class, RequireOperator::class, 'password.confirm', 'throttle:10,1']);
Route::post('/tenants/{tenant}/workspaces/{workspace}/projects/{project}/extensions/billing-license/{order}', [ExtensionsController::class, 'claimBillingLicense'])->whereUuid('order')->middleware(['auth', 'verified', VerifyTenant::class, RequireOperator::class, 'password.confirm', 'throttle:10,1']);
Route::post('/tenants/{tenant}/workspaces/{workspace}/projects/{project}/extensions/billing-maintenance/{order}', [ExtensionsController::class, 'claimBillingMaintenance'])->whereUuid(['tenant', 'workspace', 'project', 'order'])->middleware(['auth', 'verified', VerifyTenant::class, RequireOperator::class, 'password.confirm', 'throttle:6,1,billing-maintenance:']);
Route::post('/tenants/{tenant}/workspaces/{workspace}/projects/{project}/extensions/rights', [ExtensionsController::class, 'import'])->middleware(['auth', 'verified', VerifyTenant::class, RequireOperator::class, 'password.confirm', 'throttle:10,1']);

Route::middleware(['auth', 'verified', RequireOperator::class, 'password.confirm'])->group(function () {
    Route::get('/operator/modules', [OfficialModuleController::class, 'index']);
    Route::post('/operator/modules/{id}', [OfficialModuleController::class, 'change'])->middleware('throttle:10,1');
    Route::get('/operator/installation', [InstallationController::class, 'show']);
    Route::post('/operator/installation/branding', [InstallationController::class, 'branding']);
    Route::post('/operator/installation/branding/cover', [InstallationController::class, 'cover']);
    Route::post('/operator/installation/branding/reset', [InstallationController::class, 'resetBranding']);
    Route::put('/operator/installation/currency', [InstallationController::class, 'currency']);
});

Route::post('/tenants/{tenant}/workspaces/{workspace}/extensions/access/{product}', TenantModuleAssignmentController::class)
    ->whereUuid(['tenant', 'workspace'])->middleware(['auth', 'verified', VerifyTenant::class, 'password.confirm', 'throttle:60,1']);

Route::post('/tenants/{tenant}/workspaces/{workspace}/extensions/manual-fulfillment/{grant}', [TenantModuleAssignmentController::class, 'receiveManualBilling'])
    ->whereUuid(['tenant', 'workspace', 'grant'])->middleware(['auth', 'verified', VerifyTenant::class, RequireOperator::class, 'throttle:5,1']);

Route::get('/tenants/{tenant}/workspaces/{workspace}/extensions/manual-fulfillment', [TenantModuleAssignmentController::class, 'manualFulfillment'])
    ->whereUuid(['tenant', 'workspace'])->middleware(['auth', 'verified', VerifyTenant::class, RequireOperator::class, 'throttle:12,1'])->name('extensions.manual-fulfillment');

Route::get('/tenants/{tenant}/workspaces/{workspace}/extensions/access', [TenantModuleAssignmentController::class, 'index'])
    ->whereUuid(['tenant', 'workspace'])->middleware(['auth', 'verified', VerifyTenant::class]);

Route::post('/tenants/{tenant}/extensions/purchases/{product}/{order}', [TenantModuleAssignmentController::class, 'claim'])
    ->whereUuid(['tenant', 'order'])->middleware(['auth', 'verified', VerifyTenant::class, 'password.confirm', 'throttle:10,1']);

// Tenant purchase is distinct from the global installation storefront and package updater.
Route::get('/tenants/{tenant}/workspaces/{workspace}/extensions/billing-purchase', [TenantBillingPurchaseController::class, 'show'])
    ->whereUuid(['tenant', 'workspace'])->middleware(['auth', 'verified', VerifyTenant::class, 'password.confirm', 'throttle:30,1']);
Route::post('/tenants/{tenant}/workspaces/{workspace}/extensions/billing-purchase', [TenantBillingPurchaseController::class, 'action'])
    ->whereUuid(['tenant', 'workspace'])->middleware(['auth', 'verified', VerifyTenant::class, 'password.confirm', 'throttle:30,1']);
