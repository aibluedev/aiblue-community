<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Identity\Invitations;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Identity\ProfileFields;
use App\Platform\Identity\PublicChatOnboarding;
use App\Platform\Identity\RegistrationPolicy;
use App\Platform\Identity\UserDirectory;
use App\Platform\Tenancy\TenantContext;
use App\Policies\WorkspacePolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class UserManagementController extends Controller
{
    private function workspace(Request $r): ?string
    {
        return $r->route('workspace');
    }

    public function index(Request $r, UserDirectory $users): Response
    {
        $w = $this->workspace($r);
        $filters = $r->validate(['q' => ['nullable', 'string', 'max:120'], 'status' => ['nullable', 'in:active,pending,suspended'], 'role' => ['nullable', Rule::in($w ? ['admin', 'member'] : ['installation_admin', 'member'])], 'page' => ['nullable', 'integer', 'min:1', 'max:100000']]);

        return Inertia::render('management/users', ['directory' => $users->listing($filters, $w), 'filters' => $filters, 'workspaces' => $w ? [] : $users->workspaces(), 'workspace' => $w ? DB::table('workspaces')->where('id', $w)->first(['id', 'tenant_id', 'name']) : null]);
    }

    public function show(Request $r, UserDirectory $users): Response
    {
        $w = $this->workspace($r);

        $detail = $users->detail((int) $r->route('user'), $w);
        $workspaces = [];
        if ($w === null) {
            foreach ($detail['memberships'] as $membership) {
                if ($membership['access_status'] === 'active') {
                    $tenant = $membership['tenant_id'];
                    $workspaces[] = [
                        'id' => $membership['workspace_id'],
                        'name' => $membership['name'],
                        'tenant_id' => $tenant,
                        'tenant_name' => DB::table('tenants')->where('id', $tenant)->value('name'),
                        'can_manage_tenant' => app(WorkspacePolicy::class)->manage($r->user()->id, $tenant),
                    ];
                }
            }
        }

        return Inertia::render('management/user', ['detail' => $detail, 'catalog' => $w ? [] : app(PlanFoundation::class)->catalog(), 'workspaces' => $w ? [] : $users->workspaces(), 'entitlementWorkspaces' => $workspaces, 'workspace' => $w ? DB::table('workspaces')->where('id', $w)->first(['id', 'tenant_id', 'name']) : null]);
    }

    public function profile(Request $r, UserDirectory $users): RedirectResponse
    {
        $users->authorize();
        app(ProfileFields::class)->update(User::findOrFail((int) $r->route('user')), $r->all(), true);

        return back()->with('status', 'Profile updated.');
    }

    public function status(Request $r, UserDirectory $users): RedirectResponse
    {
        $users->changeAccount((int) $r->route('user'), $r->all());

        return back()->with('status', 'Account access updated.');
    }

    public function access(Request $r, UserDirectory $users): RedirectResponse
    {
        $w = $this->workspace($r);
        $d = $r->validate(['role' => ['required', 'in:admin,member'], 'access_status' => ['required', 'in:active,suspended'], 'access_scope' => ['nullable', 'in:full,project'], 'tenant_id' => ['nullable', 'uuid'], 'workspace_id' => ['nullable', 'uuid']]);
        if ($w) {
            $users->workspaceAccess($w, (int) $r->route('user'), $d['role'], $d['access_status'], $d['access_scope'] ?? null);
        } else {
            $users->authorize();
            abort_unless(isset($d['tenant_id'], $d['workspace_id']), 422);
            app(TenantContext::class)->run($r->user()->id, $d['tenant_id'], fn () => $users->workspaceAccess($d['workspace_id'], (int) $r->route('user'), $d['role'], $d['access_status'], $d['access_scope'] ?? null));
        }

        $detail = $w
            ? '/tenants/'.$r->route('tenant').'/workspaces/'.$w.'/administration/users/'
            : '/operator/users/';

        return redirect($detail.$r->route('user'))->with('status', 'Workspace access updated.');
    }

    public function invite(Request $r, UserDirectory $users): RedirectResponse
    {
        $w = $this->workspace($r);
        $users->authorize($w, true);
        $d = $r->validate(['email' => ['required', 'email', 'max:255'], 'tenant_id' => ['nullable', 'uuid'], 'workspace_id' => ['nullable', 'uuid']]);
        if ($w) {
            app(Invitations::class)->issue($w, $d['email']);
        } else {
            abort_unless(isset($d['tenant_id'], $d['workspace_id']), 422);
            app(TenantContext::class)->run($r->user()->id, $d['tenant_id'], fn () => app(Invitations::class)->issue($d['workspace_id'], $d['email']));
        }

        return back()->with('status', 'Invitation sent.');
    }

    public function policy(UserDirectory $users, PublicChatOnboarding $onboarding): Response
    {
        $users->authorize();

        return Inertia::render('management/policy', ['policy' => DB::table('user_management_settings')->where('id', 1)->first(['registration_policy', 'version']), 'publicChat' => $onboarding->operatorOptions($users), 'fields' => DB::table('profile_fields')->orderBy('key')->get()->map(fn ($f) => [...(array) $f, 'options' => json_decode($f->options, true)])]);
    }

    public function savePolicy(Request $r): RedirectResponse
    {
        $d = $r->validate(['registration_policy' => ['required', 'in:invitation,approval,verified'], 'version' => ['required', 'integer']]);
        app(RegistrationPolicy::class)->configure($d['registration_policy'], $d['version']);

        return back()->with('status', 'Registration policy saved.');
    }

    public function saveField(Request $r): RedirectResponse
    {
        $data = $r->all();
        // Textarea lines, not executable configuration or JSON.
        $data['options'] = preg_split('/\R/u', trim((string) $r->input('options_text', '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        app(ProfileFields::class)->configure($data);

        return back()->with('status', 'Profile field saved.');
    }

    public function plans(): Response
    {
        return Inertia::render('management/plans', ['catalog' => app(PlanFoundation::class)->catalog()]);
    }

    public function savePlan(Request $r): RedirectResponse
    {
        app(PlanFoundation::class)->savePlan($r->all());

        return back()->with('status', 'Plan saved. Existing assignments retain their snapshot.');
    }

    public function entitlement(Request $r, UserDirectory $users): RedirectResponse
    {
        $users->authorize();
        $d = $r->validate(['action' => ['required', 'in:assign,credit'], 'scope' => ['required', 'in:installation,tenant,workspace'], 'tenant_id' => ['exclude_if:scope,installation', 'required', 'uuid'], 'workspace_id' => ['exclude_unless:scope,workspace', 'required', 'uuid'], 'plan_id' => ['exclude_unless:action,assign', 'required', 'uuid', 'exists:foundation_plans,id'], 'delta' => ['exclude_unless:action,credit', 'required', 'integer', 'between:-1000000000,1000000000'], 'reason' => ['exclude_unless:action,credit', 'required', 'string', 'min:8', 'max:240'], 'idempotency_key' => ['required', 'uuid']]);
        $apply = function () use ($r, $d, $users) {
            $user = (int) $r->route('user');
            $plans = app(PlanFoundation::class);
            $w = $d['scope'] === 'workspace' ? ($d['workspace_id'] ?? null) : null;
            if ($d['scope'] !== 'installation') {
                $context = app(TenantContext::class);
                if ($w !== null) {
                    $users->authorize($w, true);
                    $eligible = DB::table('workspace_memberships')->where('tenant_id', $context->tenantId())->where('workspace_id', $w)->where('user_id', $user)->where('access_status', 'active')->exists();
                } else {
                    $context->authorizeAdmin();
                    $eligible = DB::table('tenant_memberships')->where('tenant_id', $context->tenantId())->where('user_id', $user)->exists();
                }
                if (! $eligible) {
                    throw ValidationException::withMessages([$w === null ? 'tenant_id' : 'workspace_id' => __('The selected user needs active access to this scope before you can assign a plan or adjust its credits.')]);
                }
            }

            if ($d['action'] === 'assign') {
                $plans->assign($user, $d['plan_id'], $d['scope'], $w, $d['idempotency_key']);
            } else {
                $plans->adjust($user, (int) $d['delta'], $d['reason'], $d['scope'], $w, $d['idempotency_key']);
            }
        };
        if ($d['scope'] === 'installation') {
            $apply();
        } else {
            app(TenantContext::class)->run($r->user()->id, $d['tenant_id'], $apply);
        }

        return back()->with('status', 'Manual entitlement recorded. No payment or token allowance changed.');
    }
}
