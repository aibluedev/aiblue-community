<?php

use App\Http\Controllers\DocumentController;
use App\Http\Middleware\AIRequestLimits;
use App\Http\Middleware\VerifyTenant;
use Illuminate\Support\Facades\Route;

Route::get('/documents', [DocumentController::class, 'landing'])->middleware(['auth', 'verified']);
Route::prefix('/tenants/{tenant}/workspaces/{workspace}')->middleware(['auth', 'verified', VerifyTenant::class])->group(function () {
    Route::get('/documents', [DocumentController::class, 'workspace']);
    Route::prefix('/projects/{project}/documents')->group(function () {
        Route::middleware(AIRequestLimits::class.':document_read')->group(function () {
            Route::get('/', [DocumentController::class, 'index']);
            Route::get('/response-projection', [DocumentController::class, 'responseProjection']);
            Route::get('/{document}', [DocumentController::class, 'show'])->whereUuid('document');
            Route::get('/{document}/revisions/{revision}/export', [DocumentController::class, 'export'])->whereUuid('document')->whereUuid('revision');
        });
        Route::post('/upload', [DocumentController::class, 'upload'])->middleware(AIRequestLimits::class.':document_upload');
        Route::middleware(AIRequestLimits::class.':document_write')->group(function () {
            Route::post('/', [DocumentController::class, 'create']);
            Route::post('/from-run', [DocumentController::class, 'workingResponse']);
            Route::post('/from-response', [DocumentController::class, 'response']);
            Route::post('/folders', [DocumentController::class, 'folder']);
            Route::post('/folders/{folder}', [DocumentController::class, 'folder']);
            Route::post('/{document}/save', [DocumentController::class, 'save'])->whereUuid('document');
            Route::post('/{document}/organize', [DocumentController::class, 'organize'])->whereUuid('document');
            Route::post('/{document}/duplicate', [DocumentController::class, 'duplicate'])->whereUuid('document');
            Route::post('/{document}/restore-version', [DocumentController::class, 'restoreVersion'])->whereUuid('document');
            Route::post('/{document}/expose', [DocumentController::class, 'expose'])->whereUuid('document');
        });
    });
});
