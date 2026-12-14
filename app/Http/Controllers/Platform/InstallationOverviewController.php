<?php

namespace App\Http\Controllers\Platform;

use App\Contracts\MerchantBillingTotals;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Identity\UserDirectory;
use App\Platform\Operations\InstallationMeasurements;
use App\Platform\Operations\Readiness;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Updates\HostUpdates;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class InstallationOverviewController
{
    public function __invoke(Request $request, Readiness $readiness, HostUpdates $updates, InstallationMeasurements $measurements): Response
    {
        abort_unless($request->user()->isActive(), 403);
        $range = $request->validate(['days' => ['sometimes', 'integer', Rule::in([7, 30, 90])], 'billing_workspace' => ['sometimes', 'uuid']]);
        $days = (int) ($range['days'] ?? 30);
        $now = now();
        $since = $now->copy()->subDays($days);
        $user = $request->user();
        $inspection = $updates->inspect($user->id);
        $release = $inspection['status'];
        $heartbeat = $readiness->workerHeartbeat();

        // Installation operators already have access to the installation user directory.
        // Count each user row once and never return identities in this projection.
        $activity = [
            'signedIn' => DB::table('users')->whereBetween('last_login_at', [$since, $now])->count(),
            'verified' => DB::table('users')->whereBetween('email_verified_at', [$since, $now])->count(),
            'pendingInvitations' => DB::table('invitations')->whereNull('accepted_at')->whereNull('declined_at')
                ->whereNull('revoked_at')->where('expires_at', '>', $now)->count(),
        ];

        $response = Inertia::render('platform/installation-overview', [
            'days' => $days,
            'activity' => $activity,
            'billing' => $this->billing($range['billing_workspace'] ?? null),
            'system' => [
                'checkedAt' => $now->toIso8601String(),
                'ready' => $readiness->ready(),
                'workerAt' => $heartbeat === null ? null : gmdate(DATE_ATOM, $heartbeat),
                'workerStale' => $heartbeat !== null && time() - $heartbeat > 120,
                'queueDepth' => $measurements->queueDepth(),
                'privateVolume' => $measurements->privateVolume(),
                'releaseIssue' => $inspection['issue'],
                'backup' => $release['backup'] ?? null,
                'installed' => $release['installed'] ?? null,
                'edition' => $release['edition'] ?? null,
                'candidate' => $release['candidate']['version'] ?? null,
                'updateBlocker' => ($release['blocker'] ?? null) === 'disk' ? 'disk' : null,
            ],
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /** @return array<string, mixed> */
    private function billing(?string $selected): array
    {
        $result = ['state' => 'unavailable', 'workspaces' => [], 'selected' => null, 'totals' => null];
        if (! app()->bound(MerchantBillingTotals::class)) {
            return $result;
        }

        try {
            AuthenticationSettings::authorize();
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 403) {
                throw $exception;
            }

            return [...$result, 'state' => 'confirm'];
        }

        $workspaces = app(UserDirectory::class)->operatingWorkspaces();
        $result['workspaces'] = array_map(fn ($workspace) => [
            'id' => $workspace['id'], 'name' => $workspace['name'],
        ], $workspaces);
        $workspace = collect($workspaces)->firstWhere('id', $selected);
        abort_if($selected !== null && $workspace === null, 403);
        if ($workspace === null) {
            return [...$result, 'state' => $workspaces ? 'select' : 'unavailable'];
        }

        $result['selected'] = $selected;
        try {
            $result['totals'] = app(TenantContext::class)->run((int) auth()->id(), $workspace['tenant_id'],
                fn () => app(MerchantBillingTotals::class)->totals($workspace['id']));
        } catch (RecordNotFoundException) {
            return $result;
        } catch (HttpExceptionInterface $exception) {
            if (! in_array($exception->getStatusCode(), [403, 404], true)) {
                throw $exception;
            }

            return $result;
        }

        return [...$result, 'state' => 'available'];
    }
}
