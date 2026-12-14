<?php

use App\Http\Controllers\Installation\LanguageController as Languages;
use App\Http\Middleware\RequireOperator;
use App\Platform\Localization\PackFormat;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', RequireOperator::class, 'password.confirm'])->prefix('/operator/languages')->group(function () {
    Route::get('/', [Languages::class, 'index']);
    Route::post('/preview', [Languages::class, 'preview'])->middleware('throttle:5,1');
    Route::post('/import', [Languages::class, 'import'])->middleware('throttle:10,1');
    Route::post('/default', [Languages::class, 'defaults'])->middleware('throttle:10,1');
    Route::prefix('/{locale}')->where(['locale' => PackFormat::LOCALE_PATTERN])->group(function () {
        Route::get('/export', [Languages::class, 'export']);
        Route::put('/draft', [Languages::class, 'edit'])->middleware('throttle:20,1');
        Route::post('/publish', [Languages::class, 'publish'])->middleware('throttle:10,1');
        Route::post('/versions/{version}/restore', [Languages::class, 'restore'])->whereUuid('version')->middleware('throttle:10,1');
    });
});
