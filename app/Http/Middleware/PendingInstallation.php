<?php

namespace App\Http\Middleware;

use App\Platform\Installation\InstallerLanguage;
use App\Platform\Installation\InstallerState;
use Closure;
use Illuminate\Http\Request;

/** Only an explicitly prepared private bootstrap can enter setup; never infer it from DB failure. */
final class PendingInstallation
{
    public function handle(Request $request, Closure $next): mixed
    {
        $state = app(InstallerState::class);
        if ($state->requiresRuntimeHandoff() && ! $request->is('install', 'install/*', 'up', 'ready')) {
            return response(app(InstallerLanguage::class)->text('Installation is sealed. Finish or resume the host setup coordinator before sign-in; its migration credentials must be removed first.', config('app.locale')), 503)->header('Cache-Control', 'private, no-store');
        }
        if ($state->available() && ! $request->is('install', 'install/*', 'up', 'ready')) {
            return $request->isMethodSafe()
                ? redirect('/install')->header('Cache-Control', 'private, no-store')
                : response('installation_in_progress', 503)->header('Cache-Control', 'private, no-store');
        }

        return $next($request);
    }
}
