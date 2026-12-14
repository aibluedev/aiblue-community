<?php

namespace App\Platform\Identity;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AuthenticationSettings
{
    public const PROVIDERS = ['google', 'github'];

    public static function authorize(): void
    {
        $user = auth()->user();
        abort_unless($user?->isActive() && $user->is_operator && $user->two_factor_confirmed_at, 403);
        self::recent();
    }

    public static function recent(): void
    {
        abort_unless(session('auth.password_confirmed_at', 0) >= time() - (int) config('auth.password_timeout', 10800), 403, 'recent_authentication_required');
    }

    public function callback(string $provider, ?string $origin = null): string
    {
        abort_unless(in_array($provider, self::PROVIDERS, true), 404);
        $origin ??= $this->origin();
        abort_unless(in_array($origin, config('identity.origins'), true), 422, 'identity_origin_unavailable');

        return $origin.'/auth/'.$provider.'/callback';
    }

    public function origin(): string
    {
        $origin = config('identity.origin');
        abort_unless(in_array($origin, config('identity.origins'), true), 422, 'identity_origin_unavailable');

        return $origin;
    }

    /** @return list<string> */
    public function available(): array
    {
        if (! in_array(config('identity.origin'), config('identity.origins'), true)) {
            return [];
        }

        return array_values(array_map(fn ($provider) => (string) $provider, DB::table('identity_providers')->whereIn('provider', self::PROVIDERS)->where('enabled', true)->where('client_id', '<>', '')->whereNotNull('client_secret')->pluck('provider')->all()));
    }

    /** Server-only. Never return this record or its secret in a controller response.
     * @return array{client_id:string,client_secret:string,version:string,callback:string} */
    public function connection(string $provider): array
    {
        abort_unless(in_array($provider, $this->available(), true), 422, 'identity_provider_unavailable');
        $row = DB::table('identity_providers')->where('provider', $provider)->firstOrFail();

        return ['client_id' => $row->client_id, 'client_secret' => Crypt::decryptString($row->client_secret), 'version' => $row->version, 'callback' => $this->callback($provider)];
    }

    /** @return list<array<string,mixed>> */
    public function metadata(): array
    {
        self::authorize();

        return array_map(function ($provider) {
            $row = DB::table('identity_providers')->where('provider', $provider)->firstOrFail();

            return ['provider' => $provider, 'enabled' => (bool) $row->enabled, 'client_id' => $row->client_id, 'secret_saved' => $row->client_secret !== null, 'version' => $row->version, 'callbacks' => array_map(fn ($origin) => ['url' => $this->callback($provider, $origin), 'planned' => $origin === 'https://app.aiblue.dev'], config('identity.origins'))];
        }, self::PROVIDERS);
    }

    /** @param array<string,mixed> $data */
    public function save(string $provider, array $data): void
    {
        self::authorize();
        abort_unless(in_array($provider, self::PROVIDERS, true), 404);
        DB::transaction(function () use ($provider, $data) {
            $row = DB::table('identity_providers')->where('provider', $provider)->lockForUpdate()->firstOrFail();
            if ($row->version !== ($data['version'] ?? null)) {
                throw ValidationException::withMessages(['version' => 'Configuration changed. Refresh this page before saving.']);
            }
            $secret = ! empty($data['client_secret']) ? Crypt::encryptString($data['client_secret']) : $row->client_secret;
            if ($data['enabled'] && (! $secret || ! $data['client_id'])) {
                throw ValidationException::withMessages(['enabled' => 'Client ID and secret are required before enabling sign-in.']);
            }
            DB::table('identity_providers')->where('provider', $provider)->update(['enabled' => $data['enabled'], 'client_id' => $data['client_id'] ?? '', 'client_secret' => $secret, 'version' => (string) Str::uuid(), 'updated_at' => now()]);
        });
    }
}
