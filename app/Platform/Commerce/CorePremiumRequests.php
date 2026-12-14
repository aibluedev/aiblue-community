<?php

namespace App\Platform\Commerce;

use App\Contracts\CommunityCommerceAuthority;
use App\Contracts\HostedStorefront;
use App\Platform\Modules\BillingLicenseDelivery;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class CorePremiumRequests
{
    public const PATH = '/official-store/core-premium-requests/v1';

    public static function message(string $action, string $installation, string $tenant, string $workspace, string $time, string $nonce): string
    {
        return implode("\n", ['aiblue-core-premium-request-v1', 'POST', self::PATH, $action, $installation, $tenant, $workspace, $time, $nonce]);
    }

    /** @return array{status: string} */
    public function contact(string $tenant, string $workspace, bool $submit, CommunityDeliveryIdentity $identity): array
    {
        $origin = config('official_modules.commerce_origin') ?: 'https://platform.aiblue.dev';
        $installation = config('ai.installation_id');
        abort_unless(is_string($origin) && BillingLicenseDelivery::validOrigin($origin)
            && is_string($installation) && CommunityCommerceProtocol::installationId($installation), 503, 'commerce_unavailable');
        $scope = ['tenant' => $tenant, 'workspace' => $workspace, 'installation' => $installation];
        $intents = DB::table('core_premium_request_intents');
        if ($submit) {
            $intents->insertOrIgnore($scope);
        } elseif (! $intents->where($scope)->exists()) {
            return ['status' => 'none'];
        }

        $action = $submit ? 'submit' : 'status';
        $time = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $key = $identity->key();
        try {
            $signature = base64_encode(sodium_crypto_sign_detached(self::message($action, $installation, $tenant, $workspace, $time, $nonce), $key));
        } finally {
            sodium_memzero($key);
        }
        try {
            $reply = Http::acceptJson()->timeout(8)->connectTimeout(3)->withoutRedirecting()
                ->withHeaders(['X-AiBlue-Time' => $time, 'X-AiBlue-Nonce' => $nonce, 'X-AiBlue-Signature' => $signature])
                ->post($origin.self::PATH, compact('action', 'installation', 'tenant', 'workspace'));
        } catch (ConnectionException) {
            abort(503, 'commerce_unavailable');
        }
        if ($reply->status() === 409 && $reply->json('status') === 'pairing_required') {
            if (! $submit) {
                return ['status' => 'none'];
            }
            $enrollment = app(CommunityCommerceEnrollment::class)->stage($identity, $origin);
            if (($enrollment['pairing_available'] ?? true) === false) {
                return ['status' => 'pairing_review'];
            }

            return $enrollment['status'] === 'verified' ? ['status' => 'none'] : [
                'status' => 'pairing_required', 'pairing_url' => $origin.'/official-store/community-enroll#'.$enrollment['enrollment_id'],
            ];
        }
        $status = $reply->json('status');
        abort_unless($reply->ok() && in_array($status, ['none', 'pending', 'approved', 'declined'], true), 503, 'commerce_unavailable');

        return ['status' => $status];
    }

    public function record(string $installation, string $tenant, string $workspace, string $key, bool $submit): string
    {
        $scope = ['installation' => $installation, 'tenant' => $tenant, 'workspace' => $workspace, 'key_digest' => hash('sha256', $key)];
        $table = DB::table('central_core_premium_requests');
        if ($submit) {
            $table->insertOrIgnore([...$scope, 'id' => (string) Str::uuid(), 'status' => 'pending', 'created_at' => now()]);
        }

        return $table->where($scope)->value('status') ?? 'none';
    }

    public static function independentInstallation(): bool
    {
        return ! app()->bound(CommunityCommerceAuthority::class) && ! app()->bound(HostedStorefront::class);
    }

    public static function canReview(): bool
    {
        $user = auth()->user();

        return app()->bound(CommunityCommerceAuthority::class) && $user?->isActive() && $user->is_operator
            && $user->two_factor_confirmed_at && in_array($user->id, config('commerce.administrator_ids', []), true);
    }

    public function decide(string $id, string $status, int $reviewer): void
    {
        $row = DB::table('central_core_premium_requests')->where('id', $id)->firstOrFail();
        $key = app(CommunityCommerceAuthority::class)->verifiedDeliveryKey($row->installation);
        abort_unless(is_string($key) && hash_equals($row->key_digest, hash('sha256', $key)), 409);
        $changed = DB::table('central_core_premium_requests')->where('id', $id)->where('status', 'pending')
            ->update(['status' => $status, 'decided_by' => $reviewer, 'decided_at' => now()]);
        abort_unless($changed || DB::table('central_core_premium_requests')->where('id', $id)->value('status') === $status, 409);
    }
}
