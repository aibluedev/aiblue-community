<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Platform\Identity\ProfileFields;
use App\Platform\Identity\UserDirectory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'avatarEditorAvailable' => Schema::hasColumn('users', 'avatar_digest') && function_exists('imagewebp'),
            'personal' => array_intersect_key($request->user()->getAttributes(), array_flip(['phone', 'country', 'language', 'management_version'])),
            'custom' => app(ProfileFields::class)->view($request->user()->id),
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        app(ProfileFields::class)->update($request->user(), $request->validated());
        if ($request->has('language')) {
            $request->session()->put('locale', $request->input('language'));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    public function avatar(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:replace,remove'],
            'management_version' => ['required', 'integer', 'min:1'],
            'avatar' => $request->input('action') === 'replace' ? ['required', 'file', 'max:512'] : ['prohibited'],
            'user_id' => ['prohibited'], 'tenant_id' => ['prohibited'], 'workspace_id' => ['prohibited'],
            'avatar_digest' => ['prohibited'], 'path' => ['prohibited'],
        ]);
        abort_unless(Schema::hasColumn('users', 'avatar_digest'), 503, 'profile_avatar_unavailable');
        try {
            app(ProfileFields::class)->avatar($request->user(), $request->file('avatar'), (int) $data['management_version'], $data['action'] === 'remove');
        } catch (HttpException $failure) {
            if ($failure->getStatusCode() === 409) {
                throw ValidationException::withMessages(['avatar' => 'profile_avatar_changed']);
            }
            if ($failure->getStatusCode() !== 422) {
                throw $failure;
            }
            throw ValidationException::withMessages(['avatar' => 'profile_avatar_image_invalid']);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile picture updated.')]);

        return to_route('profile.edit');
    }

    public function avatarImage(Request $request, string $digest): \Illuminate\Http\Response
    {
        $asset = app(ProfileFields::class)->avatarAsset($request->user(), $digest);

        // The same digest in a conditional request never authorizes a different
        // principal. Every GET rechecks SELF and active state; no public caching.
        return response($asset['bytes'], 200, [
            'Content-Type' => $asset['mime'],
            'Content-Disposition' => 'inline; filename="avatar.webp"',
            'Cache-Control' => 'private, no-store, max-age=0, must-revalidate',
            'Pragma' => 'no-cache',
            'Vary' => 'Cookie',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $user = $request->user();

        UserDirectory::deleteSelf($user);

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
