<?php

namespace App\Http\Middleware;

use App\Platform\Localization\LanguagePacks;
use Closure;
use Illuminate\Http\Request;

final class HandleLocale
{
    public function handle(Request $request, Closure $next): mixed
    {
        $packs = app(LanguagePacks::class);
        $selected = $request->user()->language ?? $request->session()->get('locale');
        $locale = $packs->resolve(is_string($selected) ? $selected : null);
        $previous = app()->getLocale();
        $translator = app('translator');
        $fallback = $translator->getFallback();
        $translator->setLoaded([]);
        app()->setLocale($locale);
        $translator->setFallback('en');
        try {
            return $next($request);
        } finally {
            app()->setLocale($previous);
            $translator->setFallback($fallback);
            $translator->setLoaded([]);
        }
    }
}
