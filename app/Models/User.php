<?php

namespace App\Models;

use App\Platform\Localization\LanguagePacks;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property bool $public_chat_eligible
 * @property string|null $public_chat_workspace_id
 * @property string $account_status
 * @property bool $is_operator
 * @property int $management_version
 * @property string $language
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['avatar_digest', 'password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'phone', 'country', 'language', 'last_login_at', 'management_version', 'public_chat_eligible', 'public_chat_workspace_id'])]
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, TwoFactorAuthenticatable;

    public function preferredLocale(): string
    {
        return app(LanguagePacks::class)->resolve($this->language);
    }

    public function isActive(): bool
    {
        return $this->account_status === 'active';
    }

    protected $attributes = ['account_status' => 'active', 'language' => 'pt_BR', 'management_version' => 1, 'chat_text_size' => 'standard'];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'management_version' => 'integer',
            'is_operator' => 'boolean',
            'public_chat_eligible' => 'boolean',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }
}
