<?php

namespace App\Platform\AI;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use League\CommonMark\CommonMarkConverter;

/** Short-lived delivery buffer, never a search index/export or durable suggestion archive. */
final class SearchPresentation
{
    // Application delivery policy, not a Google-mandated lifetime. No durable suggestions archive.
    public const DELIVERY_SECONDS = 600;

    public function __construct(private Scope $scope) {}

    private function key(string $w, string $run): string
    {
        $this->scope->get('ai_runs', $w, $run);

        return 'ai-search-delivery:'.app(TenantContext::class)->tenantId().':'.$w.':'.$run;
    }

    /** @param array<string,mixed> $data */
    public function append(string $w, string $run, string $type, array $data): void
    {
        $key = $this->key($w, $run);
        $raw = Cache::get($key);
        $value = is_string($raw) ? Scope::decode(Crypt::decryptString($raw)) : ['html' => null, 'citations' => [], 'expires_at' => now()->addSeconds(self::DELIVERY_SECONDS)->timestamp];
        if ($type === 'search.presentation') {
            $value['html'] = $data['html'];
        } else {
            $value['citations'][] = $data;
        }
        Cache::put($key, Crypt::encryptString(Scope::json($value)), now()->setTimestamp($value['expires_at']));
    }

    /** @return array<string,mixed>|null */
    public function read(string $w, string $run): ?array
    {
        $r = $this->scope->get('ai_runs', $w, $run);
        if ((int) $r->principal_id !== app(TenantContext::class)->userId()) {
            return null;
        }
        $raw = Cache::get($this->key($w, $run));

        return is_string($raw) ? Scope::decode(Crypt::decryptString($raw)) : null;
    }

    /** Initiating user's history text only. No active links, images, suggestion archive or export. */
    public function historyText(string $content): string
    {
        $html = (string) (new CommonMarkConverter(['html_input' => 'strip', 'allow_unsafe_links' => false]))->convert($content);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('~(?:https?://|www\.)[^\s<>]+~ui', '', $text));
    }
}
