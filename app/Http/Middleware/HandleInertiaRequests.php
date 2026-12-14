<?php

namespace App\Http\Middleware;

use App\Platform\Identity\ProfileFields;
use App\Platform\Installation\BrandingSettings;
use App\Platform\Localization\LanguagePacks;
use App\Platform\Modules\ExtensionNavigationEntries;
use App\Platform\Privacy\LegalDocuments;
use App\Platform\Privacy\PrivacyPreferences;
use App\Platform\Privacy\TermsAcceptance;
use App\Platform\Products\Storefront;
use App\Policies\WorkspacePolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // Presentation hints only. Each share() owns its cache; route/business
        // authorization continues through the unchanged live policy methods.
        $navigationHints = [];
        $navigationHint = static function (string $permission, int $principal, string $tenant, string $workspace) use (&$navigationHints): bool {
            $key = $principal.'|'.$tenant.'|'.$workspace.'|'.$permission;
            if (! array_key_exists($key, $navigationHints)) {
                $policy = app(WorkspacePolicy::class);
                $navigationHints[$key] = match ($permission) {
                    'view' => $policy->view($principal, $tenant, $workspace),
                    'manage' => $policy->manage($principal, $tenant),
                    'members' => $policy->manageMembers($principal, $tenant, $workspace),
                    default => throw new \LogicException('Unknown navigation hint'),
                };
            }

            return $navigationHints[$key];
        };

        $locale = app()->getLocale();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'branding' => fn () => app(BrandingSettings::class)->public(),
            'locale' => $locale,
            'privacy' => fn () => app(PrivacyPreferences::class)->projection($request),
            'legalLinks' => fn () => app(LegalDocuments::class)->links($locale),
            'termsPending' => fn () => $request->user() && app(TermsAcceptance::class)->pending($request->user()),
            'termsPresentation' => fn () => $request->is('register', 'invitations/*') ? app(TermsAcceptance::class)->presentation($request) : null,
            'localization' => Inertia::once(fn () => app(LanguagePacks::class)->projection($locale))
                ->as(app(LanguagePacks::class)->projectionKey($locale)),
            'status' => $request->session()->get('status'),
            'auth' => fn () => [
                'user' => $request->user() ? [...$request->user()->toArray(), 'avatar' => app(ProfileFields::class)->presentation($request->user())['avatar']] : null,
            ],
            'administrationWorkspaceName' => fn () => $request->user() && is_string($request->route('tenant')) && is_string($request->route('workspace')) && $navigationHint('view', $request->user()->id, $request->route('tenant'), $request->route('workspace')) ? DB::table('workspaces')->where('tenant_id', $request->route('tenant'))->where('id', $request->route('workspace'))->value('name') : null,
            'canManageUsers' => fn () => $request->user() && is_string($request->route('tenant')) && is_string($request->route('workspace')) && $navigationHint('members', $request->user()->id, $request->route('tenant'), $request->route('workspace')),
            'canAdminister' => fn () => $request->user()?->is_operator && $request->user()->isActive() && is_string($request->route('tenant')) && is_string($request->route('workspace')) && $navigationHint('manage', $request->user()->id, $request->route('tenant'), $request->route('workspace')) && $navigationHint('view', $request->user()->id, $request->route('tenant'), $request->route('workspace')),
            'tenantExtensionAccess' => fn () => $request->user() && is_string($request->route('tenant')) && is_string($request->route('workspace'))
                && $navigationHint('manage', $request->user()->id, $request->route('tenant'), $request->route('workspace'))
                && $navigationHint('view', $request->user()->id, $request->route('tenant'), $request->route('workspace'))
                ? '/tenants/'.$request->route('tenant').'/workspaces/'.$request->route('workspace').'/extensions/access' : null,
            'extensionNavigation' => fn () => app(ExtensionNavigationEntries::class)->forRequest($request),
            'installationExtensions' => fn () => app(Storefront::class)->navigation($request->user())['marketplace'],
            ...($request->user() && Route::has('optional.skills') ? ['skillsNavigation' => '/skills'] : []),
            ...($request->user() && Route::has('counsel.home') && isset(config('official_modules.compiled', [])['official.ai-counsel'])
                ? ['counselNavigation' => route('counsel.home', absolute: false)] : []),
            'coreApiOperations' => fn () => app(Storefront::class)->installationOperator($request->user())
                && in_array($request->user()?->id, config('commerce.administrator_ids', []), true)
                && Route::has('official-store.operations')
                    ? route('official-store.operations', absolute: false).'#core-api'
                    : null,
            'commerceNavigation' => fn () => app(Storefront::class)->navigation(
                $request->user(),
                is_string($request->route('tenant')) && is_string($request->route('workspace')) ? $request->route('workspace') : null,
            ),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
