<?php

use App\Http\Controllers\AI\ChatController;
use App\Http\Controllers\AI\ShareController;
use App\Http\Controllers\Installation\LegalController;
use App\Http\Controllers\Platform\AdministrationController;
use App\Http\Controllers\Platform\HealthController;
use App\Http\Controllers\Platform\InstallationOverviewController;
use App\Http\Controllers\Platform\InvitationController;
use App\Http\Controllers\Platform\WorkspaceController;
use App\Http\Controllers\Settings\PrivacyController;
use App\Http\Middleware\RequireOperator;
use App\Http\Middleware\VerifyTenant;
use App\Platform\Identity\ProfileFields;
use App\Platform\Localization\LanguagePacks;
use App\Platform\Localization\PackFormat;
use App\Platform\Privacy\LegalDocuments;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;

Route::get('/shared/{token}', [ShareController::class, 'show'])->where('token', '[A-Za-z0-9_-]{100,2000}')->middleware('throttle:60,1');
Route::redirect('/', '/chat')->name('home');
Route::get('/ready', HealthController::class)->middleware('throttle:60,1');
Route::post('/locale', function (Request $request) {
    $data = $request->validate(['entry' => ['sometimes', 'string', Rule::in(['connectors'])], 'kind' => ['sometimes', Rule::in(LegalDocuments::KINDS)], 'page' => ['sometimes', 'integer', 'between:1,100000'], 'document_locale' => ['sometimes', 'string', 'regex:/\A'.PackFormat::LOCALE_PATTERN.'\z/'], 'catalog_locale' => ['sometimes', 'string', 'regex:/\A'.PackFormat::LOCALE_PATTERN.'\z/'], 'recording' => ['sometimes', 'uuid'], 'operation' => ['sometimes', 'uuid'], 'draft' => ['sometimes', 'uuid'], 'project_id' => ['sometimes', 'uuid'], 'q' => ['sometimes', 'string', 'max:120'], 'locale' => ['required', Rule::in(array_column(app(LanguagePacks::class)->enabled(), 'locale'))], 'return_to' => ['required', 'string', 'regex:~\A/(?!/)[A-Za-z0-9/_-]*\z~']]);
    if ($request->user()) {
        app(ProfileFields::class)->language($request->user(), $data['locale']);
    }
    $request->session()->put('locale', $data['locale']);

    $query = array_intersect_key($data, array_flip(['draft', 'project_id', 'q', 'operation', 'recording', 'catalog_locale', 'kind', 'document_locale', 'page', 'entry']));

    return redirect($data['return_to'].($query ? '?'.http_build_query($query) : ''));
})->name('locale');
Route::get('/invitations/{token}', [InvitationController::class, 'show'])->middleware('throttle:20,1');
Route::post('/invitations/{token}', [InvitationController::class, 'store'])->middleware('throttle:5,1');
Route::post('/invitations/{token}/decline', [InvitationController::class, 'decline'])->middleware(['auth', 'throttle:5,1']);
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/chat', [ChatController::class, 'landing'])->name('chat');
    Route::get('/dashboard', [WorkspaceController::class, 'index'])->name('dashboard');
    Route::get('/operator/overview', InstallationOverviewController::class)
        ->middleware(RequireOperator::class)->name('operator.overview');
    Route::get('/operator', [AdministrationController::class, 'show'])
        ->middleware([RequireOperator::class, 'password.confirm'])->name('operator');
    Route::prefix('/tenants/{tenant}/workspaces/{workspace}')->middleware(VerifyTenant::class)->group(function () {
        Route::get('/', [WorkspaceController::class, 'show'])->name('workspace');
        Route::get('/search', [WorkspaceController::class, 'search']);
        Route::get('/records/{record}', [WorkspaceController::class, 'record']);
        Route::get('/objects/{record}', [WorkspaceController::class, 'object']);
        Route::get('/export', [WorkspaceController::class, 'export']);
        Route::get('/events', [WorkspaceController::class, 'events']);
        Route::delete('/members', [WorkspaceController::class, 'revoke']);
        Route::post('/invitations', [WorkspaceController::class, 'invite'])->middleware('throttle:10,1');
    });
});

require __DIR__.'/settings.php';

require __DIR__.'/identity.php';

require __DIR__.'/ai.php';

require __DIR__.'/documents.php';

require __DIR__.'/management.php';

require __DIR__.'/credits.php';

require __DIR__.'/installation.php';

require __DIR__.'/affiliates.php';

require __DIR__.'/localization.php';

// Public scope is the installation configured by APP_URL, never an arbitrary tenant/Host selector.
Route::get('/legal/{kind}', [LegalController::class, 'show'])->middleware('throttle:60,1');
Route::get('/privacy/preferences', [PrivacyController::class, 'index']);
Route::post('/privacy/preferences', [PrivacyController::class, 'choose'])->middleware('throttle:20,1');
Route::middleware('auth')->group(function () {
    Route::get('/settings/privacy', [PrivacyController::class, 'index']);
    Route::post('/settings/privacy/terms', [PrivacyController::class, 'accept'])->middleware('throttle:10,1');
});
Route::middleware(['auth', 'verified', RequireOperator::class, RequirePassword::class])->prefix('/operator/legal')->group(function () {
    Route::get('/', [LegalController::class, 'index']);
    Route::post('/configuration', [LegalController::class, 'configure'])->middleware('throttle:10,1');
    Route::post('/{kind}/{locale}/draft', [LegalController::class, 'save'])->middleware('throttle:20,1');
    Route::post('/{kind}/{locale}/publish', [LegalController::class, 'publish'])->middleware('throttle:10,1');
    Route::post('/{kind}/{locale}/restore/{revision}', [LegalController::class, 'restore'])->middleware('throttle:10,1');
});

require __DIR__.'/setup.php';

require __DIR__.'/participation.php';
