<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Platform\Installation\BrandingSettings;
use App\Platform\Installation\CommercialSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class InstallationController extends Controller
{
    public function show(CommercialSettings $settings, BrandingSettings $branding): Response
    {
        return Inertia::render('management/installation', ['commercial' => $settings->configuration(), 'brandConfiguration' => $branding->configuration()]);
    }

    public function branding(Request $request, BrandingSettings $branding): \Symfony\Component\HttpFoundation\Response
    {
        $request->validate(['logo' => ['nullable', 'file'], 'favicon' => ['nullable', 'file']]);
        $branding->save($request->only(['version', 'name', 'description', 'primary', 'accent', 'remove_logo', 'remove_favicon', 'public_assets_confirmed']), $request->file('logo'), $request->file('favicon'));

        $request->session()->flash('status', 'installation_branding_updated');

        return Inertia::location('/operator/installation');
    }

    public function cover(Request $request, BrandingSettings $branding): \Symfony\Component\HttpFoundation\Response
    {
        $request->validate(['onboarding_cover' => ['nullable', 'file']]);
        $branding->saveCover($request->only(['version', 'action', 'public_assets_confirmed']), $request->file('onboarding_cover'));
        $request->session()->flash('status', 'installation_branding_updated');

        return Inertia::location('/operator/installation');
    }

    public function resetBranding(Request $request, BrandingSettings $branding): \Symfony\Component\HttpFoundation\Response
    {
        $data = $request->validate(['version' => ['required', 'uuid']]);
        $branding->reset($data['version']);

        $request->session()->flash('status', 'installation_branding_updated');

        return Inertia::location('/operator/installation');
    }

    public function asset(string $kind, string $digest, BrandingSettings $branding): \Symfony\Component\HttpFoundation\Response
    {
        $asset = $branding->asset($kind, $digest);

        return response($asset['bytes'], 200, ['Content-Type' => $asset['mime'], 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox", 'X-Robots-Tag' => 'noindex, nofollow, noarchive']);
    }

    public function currency(Request $request, CommercialSettings $settings): RedirectResponse
    {
        $settings->save($request->only(['version', 'default_currency']));

        return back()->with('status', 'installation_currency_updated');
    }
}
