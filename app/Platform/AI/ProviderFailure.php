<?php

namespace App\Platform\AI;

use Illuminate\Http\Client\Response;

/** Allowlisted diagnostic codes only. Never return upstream messages, payloads, credentials or arbitrary metadata. */
final class ProviderFailure extends \RuntimeException
{
    /** @param array<string,mixed> $diagnostic */
    public function __construct(public readonly array $diagnostic)
    {
        parent::__construct($diagnostic['code']);
    }

    public static function fromResponse(string $provider, Response $r): self
    {
        $status = $r->status();
        $reason = null;
        $allowed = ['API_KEY_INVALID', 'API_KEY_EXPIRED', 'API_KEY_SERVICE_BLOCKED', 'API_KEY_IP_ADDRESS_BLOCKED', 'API_KEY_HTTP_REFERRER_BLOCKED', 'SERVICE_DISABLED', 'BILLING_DISABLED', 'BILLING_NOT_ACTIVE', 'RATE_LIMIT_EXCEEDED', 'QUOTA_EXCEEDED', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT', 'CONSUMER_INVALID'];
        try {
            $details = $r->json('error.details', []);
        } catch (\Throwable) {
            $details = [];
        }
        foreach (is_array($details) ? $details : [] as $detail) {
            if (is_array($detail) && in_array($detail['reason'] ?? null, $allowed, true)) {
                $reason = $detail['reason'];
                break;
            }
        }
        $category = match (true) {
            in_array($reason, ['API_KEY_INVALID', 'API_KEY_EXPIRED'], true) || $status === 401 => 'authentication',
            in_array($reason, ['BILLING_DISABLED', 'BILLING_NOT_ACTIVE'], true) || $status === 402 => 'billing',
            in_array($reason, ['API_KEY_SERVICE_BLOCKED', 'API_KEY_IP_ADDRESS_BLOCKED', 'API_KEY_HTTP_REFERRER_BLOCKED', 'SERVICE_DISABLED', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT', 'CONSUMER_INVALID'], true) || $status === 403 => 'permission',
            $status === 429 => 'quota', $status === 404 => 'model_or_endpoint', in_array($status, [400, 422], true) => 'parameters',default => 'upstream_unavailable',
        };
        $code = $provider.'_'.$category.'_failed';

        return new self(['code' => $code, 'category' => $category, 'http_status' => $status, 'reason' => $reason, 'retry_after' => min(3600, max(0, (int) $r->header('Retry-After'))), 'provider' => $provider]);
    }

    /** @return array<string,mixed> */
    public function result(): array
    {
        return ['outcome' => in_array($this->diagnostic['http_status'], [400, 401, 402, 403, 404, 422, 429], true) ? 'rejected' : 'uncertain', 'code' => $this->getMessage(), 'diagnostic' => $this->diagnostic];
    }
}
