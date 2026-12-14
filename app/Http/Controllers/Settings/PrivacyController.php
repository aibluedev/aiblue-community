<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Platform\Commerce\Referrals;
use App\Platform\Privacy\PrivacyPreferences;
use App\Platform\Privacy\TermsAcceptance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class PrivacyController extends Controller
{
    public function index(Request $r, TermsAcceptance $terms): Response
    {
        return Inertia::render('privacy/preferences', ['acceptances' => $r->user() ? $terms->history($r->user()) : [], 'terms' => $terms->presentation($r)]);
    }

    public function choose(Request $r, PrivacyPreferences $privacy): JsonResponse
    {
        $saved = $privacy->choose($r, $r->all());
        $r->cookies->set(PrivacyPreferences::COOKIE, $saved['visitor']);
        $response = response()->json(['privacy' => $privacy->projection($r)])->header('Cache-Control', 'private, no-store')->withCookie(cookie(PrivacyPreferences::COOKIE, $saved['visitor'], $saved['days'] * 1440, '/', null, $r->isSecure(), true, false, 'lax'));
        if (! $privacy->allows($r, 'affiliates')) {
            $response->withoutCookie(Referrals::COOKIE);
        }

        return $response;
    }

    public function accept(Request $r, TermsAcceptance $terms): RedirectResponse
    {
        DB::transaction(function () use ($r, $terms) {
            $terms->record($r->user(), $terms->validate($r, $r->all()));
        });

        return redirect('/settings/privacy')->with('status', 'Terms version acceptance recorded. Cookie and marketing choices are separate.');
    }
}
