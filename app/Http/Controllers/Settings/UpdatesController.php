<?php

namespace App\Http\Controllers\Settings;

use App\Platform\Updates\HostUpdates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class UpdatesController
{
    public function index(Request $request, HostUpdates $updates): Response
    {
        $host = $updates->inspect($request->user()->id);
        $response = Inertia::render('settings/updates', [
            'updateStatus' => $host['status'],
            'updateIssue' => $host['issue'],
            'recentlyAuthenticated' => time() - (int) $request->session()->get('auth.password_confirmed_at', 0)
                <= (int) config('auth.password_timeout', 10800),
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function check(Request $request, HostUpdates $updates): RedirectResponse
    {
        $result = $updates->request('check', $request->user()->id);
        if (($result['accepted'] ?? false) !== true) {
            return back()->withErrors(['check' => __('The update check could not start.')]);
        }

        return redirect()->route('updates.index');
    }

    public function preview(Request $request, HostUpdates $updates): RedirectResponse
    {
        $data = $request->validate([
            'observation_sha256' => ['required', 'regex:/\A[0-9a-f]{64}\z/'],
            'selection' => ['required', 'array', 'min:1', 'max:32'],
            'selection.*' => ['required', 'string', 'distinct:strict', 'regex:/\A[0-9a-f]{64}\z/'],
        ]);
        $result = $updates->preview($request->user()->id, $data['observation_sha256'], array_values($data['selection']));
        if (($result['accepted'] ?? false) !== true) {
            return back()->withErrors(['preview' => __('The host refused the plan preview. Refresh the measured installation state and review the selection.')]);
        }

        return redirect()->route('updates.index');
    }

    public function freeze(Request $request, HostUpdates $updates): RedirectResponse
    {
        $data = $request->validate([
            'preview_sha256' => ['required', 'regex:/\A[0-9a-f]{64}\z/'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $result = $updates->freeze($request->user()->id, $data['preview_sha256']);
        if (($result['accepted'] ?? false) !== true) {
            return back()->withErrors(['freeze' => __('The reviewed plan could not be frozen. Refresh the state and create a new preview.')]);
        }

        return redirect()->route('updates.index');
    }

    public function applyPreview(Request $request, HostUpdates $updates): RedirectResponse
    {
        $data = $request->validate([
            'preview_sha256' => ['required', 'regex:/\A[0-9a-f]{64}\z/'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $result = $updates->applyPreview($request->user()->id, $data['preview_sha256']);
        if (($result['accepted'] ?? false) !== true) {
            return back()->withErrors(['release' => __('The host refused the request. Reload Updates and review its status before trying again.')]);
        }

        return redirect()->route('updates.index');
    }

    public function change(Request $request, HostUpdates $updates, string $action): RedirectResponse
    {
        $data = $request->validate([
            'release' => ['required', 'regex:/\A[0-9a-f]{64}\z/'],
            'confirmed' => in_array($action, ['apply', 'request-recovery'], true) ? 'required|accepted' : 'prohibited',
            'operation' => $action === 'request-recovery' ? ['required', 'regex:/\A[0-9a-f]{32}\z/'] : ['prohibited'],
        ]);

        $result = $action === 'request-recovery'
            ? $updates->requestRecovery($request->user()->id, $data['release'], $data['operation'])
            : $updates->request($action, $request->user()->id, $data['release']);
        if (($result['accepted'] ?? false) !== true || ($action === 'request-recovery'
            && (($result['recovery']['state'] ?? null) !== 'authorized'
                || ($result['recovery']['execution'] ?? null) !== 'not_started'))) {
            return back()->withErrors(['release' => __('The host refused the request. Reload Updates and review its status before trying again.')]);
        }

        return redirect()->route('updates.index');
    }
}
