<?php

use App\Http\Controllers\Platform\ParticipationController as P;
use App\Http\Middleware\RequireOperator;
use App\Http\Middleware\VerifyTenant;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', RequireOperator::class, 'password.confirm'])->group(function () {
    Route::get('/operator/workspaces', [P::class, 'workspaces']);
    Route::post('/operator/workspaces', [P::class, 'createWorkspace'])->middleware('throttle:5,1');
});
Route::prefix('/tenants/{tenant}/workspaces/{workspace}')->middleware(['auth', 'verified', VerifyTenant::class])->group(function () {
    Route::get('/projects/{project}/participants', [P::class, 'show'])->whereUuid('project');
    Route::middleware(['password.confirm', 'throttle:10,1'])->group(function () {
        Route::post('/projects/{project}/invitations', [P::class, 'invite'])->whereUuid('project');
        Route::put('/projects/{project}/participants/{participant}', [P::class, 'member'])->whereUuid(['project', 'participant']);
        Route::put('/projects/{project}/workspace-sharing', [P::class, 'sharing'])->whereUuid('project');
        Route::delete('/projects/{project}/invitations/{invitation}', [P::class, 'revoke'])->whereUuid(['project', 'invitation']);
        Route::post('/administration/teams', [P::class, 'team']);
        Route::put('/administration/teams/{team}', [P::class, 'team'])->whereUuid('team');
        Route::put('/administration/workspace', [P::class, 'rename']);
    });
    Route::get('/administration/teams', [P::class, 'teams']);
});
