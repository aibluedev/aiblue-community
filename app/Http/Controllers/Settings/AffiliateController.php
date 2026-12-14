<?php

namespace App\Http\Controllers\Settings;

use App\Contracts\TrackingConsent;
use App\Http\Controllers\Controller;
use App\Platform\Commerce\AffiliateConversions;
use App\Platform\Commerce\Affiliates;
use App\Platform\Commerce\Currencies;
use App\Platform\Commerce\Referrals;
use App\Platform\Identity\RegistrationPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class AffiliateController extends Controller
{
    private function checked(\Closure $action): mixed
    {
        try {
            return $action();
        } catch (HttpExceptionInterface $error) {
            if (in_array($error->getStatusCode(), [409, 422], true) && preg_match('/\Aaffiliate_[a-z_]+\z/', $error->getMessage())) {
                throw ValidationException::withMessages(['affiliate' => $error->getMessage()]);
            }

            throw $error;
        }
    }

    public function index(Request $r, Affiliates $affiliates): Response
    {
        $w = $r->route('workspace');
        $filters = $r->validate(['program' => ['nullable', 'uuid'], 'q' => ['nullable', 'string', 'max:120'], 'status' => ['nullable', 'in:pending,approved,cancelled,paid'], 'page' => ['nullable', 'integer', 'between:1,100000']]);
        $filters = [...$filters, ...$r->validate(array_fill_keys(['programs_page', 'affiliates_page', 'links_page', 'rules_page', 'events_page', 'conversions_page'], ['nullable', 'integer', 'between:1,100000']))];

        return Inertia::render('management/affiliates', ['affiliateData' => $affiliates->listing($w, $filters), 'filters' => $filters, 'currencies' => array_keys(Currencies::MINOR_UNITS), 'workspace' => $w ? DB::table('workspaces')->where('id', $w)->first(['id', 'tenant_id', 'name']) : null]);
    }

    public function own(Affiliates $affiliates): Response
    {
        return Inertia::render('management/affiliate-results', ['results' => $affiliates->ownResults()]);
    }

    public function configure(Request $request, Affiliates $affiliates): RedirectResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'version' => ['required', 'integer', 'min:0']]);
        $this->checked(fn () => $affiliates->configure($request->route('workspace'), (bool) $data['enabled'], (int) $data['version']));

        return back()->with('status', $data['enabled'] ? 'Affiliation enabled in this scope.' : 'Affiliation disabled. Historical records are preserved.');
    }

    public function create(Request $r, Affiliates $affiliates): RedirectResponse
    {
        $id = $this->checked(fn () => $affiliates->create($r->route('workspace'), $r->all()));

        return redirect(Str::beforeLast($r->url(), '/programs').'?program='.$id)->with('status', 'Affiliate program created as draft.');
    }

    public function update(Request $r, Affiliates $affiliates): RedirectResponse
    {
        $this->checked(fn () => $affiliates->update($r->route('workspace'), $r->route('program'), $r->all()));

        return back()->with('status', 'Affiliate program saved.');
    }

    public function rule(Request $r, Affiliates $affiliates): RedirectResponse
    {
        $d = $r->validate(['version' => ['required', 'integer', 'min:1'], 'configuration' => ['required', 'array']]);
        $this->checked(fn () => $affiliates->rule($r->route('workspace'), $r->route('program'), (int) $d['version'], $d['configuration']));

        return back()->with('status', 'New commission rule version saved. Historical purchases are unchanged.');
    }

    public function affiliate(Request $r, Affiliates $affiliates): RedirectResponse
    {
        $this->checked(fn () => $affiliates->affiliate($r->route('workspace'), $r->route('program'), $r->all(), $r->route('affiliate')));

        return back()->with('status', 'Affiliate saved.');
    }

    public function link(Request $r, Affiliates $affiliates): RedirectResponse
    {
        $d = $r->validate(['affiliate_id' => ['required', 'uuid']]);
        $this->checked(fn () => $affiliates->link($r->route('workspace'), $r->route('program'), $d['affiliate_id']));

        return back()->with('status', 'Referral link created.');
    }

    public function linkStatus(Request $r, Affiliates $affiliates): RedirectResponse
    {
        $d = $r->validate(['version' => ['required', 'integer', 'min:1'], 'active' => ['required', 'boolean']]);
        $this->checked(fn () => $affiliates->linkStatus($r->route('workspace'), $r->route('program'), $r->route('link'), (int) $d['version'], (bool) $d['active']));

        return back()->with('status', 'Referral link status saved. History retained.');
    }

    public function transition(Request $r, Affiliates $affiliates): RedirectResponse
    {
        $this->checked(fn () => $affiliates->transition($r->route('workspace'), $r->route('program'), $r->route('commission'), $r->all()));

        return back()->with('status', 'Commission status recorded. No funds were transferred.');
    }

    public function simulate(Request $r, AffiliateConversions $conversions): RedirectResponse
    {
        $d = $r->validate(['event' => ['required', 'array'], 'simulation_acknowledged' => ['required', 'accepted']]);
        $this->checked(fn () => $conversions->simulate($r->route('workspace'), [...$d['event'], 'program_id' => $r->route('program')]));

        return back()->with('status', 'SIMULATED conversion recorded. Excluded from real financial totals.');
    }

    public function visit(Request $r, string $token, Referrals $referrals, RegistrationPolicy $policy): RedirectResponse
    {
        if (! app(TrackingConsent::class)->allows($r, 'affiliates')) {
            return redirect('/privacy/preferences')->with('status', 'Affiliate attribution is off. Choose privacy preferences first; no visit was recorded.')->withoutCookie(Referrals::COOKIE)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        }
        $cookie = $r->cookie(Referrals::COOKIE);
        $result = $referrals->visit($token, is_string($cookie) ? $cookie : null);

        return redirect($policy->mode() === 'invitation' ? '/login' : '/register')
            ->withCookie(cookie(Referrals::COOKIE, $result['cookie'], $result['minutes'], '/', null, $r->isSecure(), true, false, 'lax'))
            ->with('status', 'Referral recorded. Registration still follows the existing account and invitation policy.')
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
