<?php

namespace App\Platform\Identity;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class ChatTypography
{
    public const SIZES = ['compact', 'standard', 'large', 'extra-large'];

    public function update(User $user, string $size): void
    {
        abort_unless(auth()->id() === $user->id, 403);
        validator(['chat_text_size' => $size], [
            'chat_text_size' => ['required', Rule::in(self::SIZES)],
        ])->validate();

        DB::transaction(function () use ($user, $size): void {
            $account = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($account->isActive(), 403);
            $account->forceFill(['chat_text_size' => $size])->save();
        });
    }
}
