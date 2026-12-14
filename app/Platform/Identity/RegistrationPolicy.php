<?php

namespace App\Platform\Identity;

use App\Models\User;
use App\Platform\Localization\LanguagePacks;
use App\Platform\Privacy\TermsAcceptance;
use Closure;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

final class RegistrationPolicy
{
    public function mode(): string
    {
        return DB::table('user_management_settings')->where('id', 1)->value('registration_policy');
    }

    public function configure(string $mode, int $version): void
    {
        AuthenticationSettings::authorize();
        abort_unless(in_array($mode, ['invitation', 'approval', 'verified'], true), 422);
        DB::transaction(function () use ($mode, $version) {
            $row = DB::table('user_management_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            abort_unless($row->version === $version, 409);
            DB::table('user_management_settings')->where('id', 1)->update(['registration_policy' => $mode, 'version' => $version + 1, ...($mode !== 'verified' ? ['public_chat_starter' => null] : [])]);
            ManagementEvents::record('registration_policy.changed', null, ['policy' => $mode]);
        });
    }

    /** @param array<string,mixed> $data */
    public function register(array $data, ?Closure $link = null): User
    {
        $user = DB::transaction(function () use ($data, $link) {
            $terms = app(TermsAcceptance::class);
            $accepted = $terms->validate(request(), $data);
            $mode = DB::table('user_management_settings')->where('id', 1)->lockForUpdate()->firstOrFail()->registration_policy;
            abort_if($mode === 'invitation', 404);
            $data['email'] = strtolower(trim((string) ($data['email'] ?? '')));
            $d = Validator::make($data, ['name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255', Rule::unique('users')], 'password' => ['required', 'confirmed', Password::min(12)], 'language' => ['required', Rule::in(array_column(app(LanguagePacks::class)->enabled(), 'locale'))]])->validate();
            $user = new User;
            $user->forceFill([...$d, 'email' => mb_strtolower($d['email']), 'account_status' => $mode === 'approval' ? 'pending' : 'active', 'is_operator' => false, 'public_chat_eligible' => $mode === 'verified']);
            $user->save();
            $terms->record($user, $accepted);
            $link?->__invoke($user);

            return $user;
        });
        event(new Registered($user));

        return $user;
    }
}
