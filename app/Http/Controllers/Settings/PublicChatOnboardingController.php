<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Platform\Identity\PublicChatOnboarding;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class PublicChatOnboardingController extends Controller
{
    public function show(Request $request, PublicChatOnboarding $onboarding): Response|RedirectResponse
    {
        $status = $onboarding->status($request->user());
        if ($status['state'] === 'enrolled' && $status['next_url'] !== null) {
            return redirect($status['next_url']);
        }

        return Inertia::render('auth/chat-onboarding', $status);
    }

    public function enroll(Request $request, PublicChatOnboarding $onboarding): RedirectResponse
    {
        return redirect($onboarding->enroll($request->user()));
    }

    public function configure(Request $request, PublicChatOnboarding $onboarding): RedirectResponse
    {
        $uuid = '[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}';
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'starter_project' => ['nullable', 'string', "regex:~\\A{$uuid}/{$uuid}/{$uuid}\\z~"],
            'starter_credits' => ['exclude_without:starter_project', 'nullable', 'required_with:starter_project', 'integer', 'between:1,1000000000'],
        ]);
        $onboarding->configure($request->user(), (int) $data['version'], $data['starter_project'] ?? null, isset($data['starter_credits']) ? (int) $data['starter_credits'] : null);

        return back()->with('status', 'Public Chat setup saved.');
    }
}
