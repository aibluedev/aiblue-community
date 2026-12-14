<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Platform\Identity\UserDirectory;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

final class AdministrationController extends Controller
{
    public function show(UserDirectory $users): Response
    {
        return Inertia::render('platform/operator', ['operatorWorkspaces' => array_map(fn (array $w) => [
            ...$w,
            'billing_url' => Route::has('operator-billing.home') ? route('operator-billing.home', ['tenant' => $w['tenant_id'], 'workspace' => $w['id']], false) : null,
        ], $users->operatingWorkspaces())]);
    }
}
