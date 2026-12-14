<?php

namespace App\Platform\AI;

use App\Jobs\CrawlWebsite;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Project-shared untrusted evidence; never instructions, Core activation or memory approval. */
final class Websites
{
    public const FETCH_ERRORS = ['invalid_public_url', 'dns_unavailable', 'private_or_reserved_destination', 'unsupported_address_family', 'peer_address_mismatch', 'crawl_time_limit', 'unsupported_content_encoding', 'page_byte_limit', 'http_transport_failed', 'outside_selected_site', 'unsafe_redirect', 'redirect_limit', 'robots_unavailable_or_denied', 'robots_disallowed', 'robots_visit_window_requires_review', 'robots_delay_exceeds_time_limit', 'invalid_crawl_bounds', 'invalid_single_page_scope', 'invalid_path_scope', 'outside_selected_path', 'http_access_denied', 'http_not_successful', 'unsupported_public_page_type', 'unsupported_or_invalid_text_encoding', 'site_noindex_restriction', 'no_static_text', 'crawl_text_limit', 'crawl_byte_limit', 'html_node_limit', 'invalid_job_size', 'invalid_job_fields', 'website_worker_failed'];

    public function __construct(private Scope $scope) {}

    /** @return array<string,int> */
    public function limits(): array
    {
        $r = ['sources' => (int) config('website_knowledge.sources_per_project'), 'pages' => (int) config('website_knowledge.max_pages'), 'depth' => (int) config('website_knowledge.max_depth')];
        abort_unless($r['sources'] >= 1 && $r['sources'] <= 100 && $r['pages'] >= 1 && $r['pages'] <= 8 && $r['depth'] >= 0 && $r['depth'] <= 2, 503, 'invalid_website_configuration');

        return [...$r, 'page_bytes' => 2097152, 'crawl_bytes' => 8388608, 'text_characters' => 1000000, 'network_seconds' => 90];
    }

    /** @return array<int,array<string,mixed>> */
    public function index(string $w, string $project): array
    {
        $this->scope->get('ai_projects', $w, $project);

        return $this->scope->table('ai_websites', $w)->where('project_id', $project)->orderByDesc('created_at')->get()->map(function ($r) use ($w) {
            $current = $r->current_version_id ? $this->scope->get('ai_website_versions', $w, $r->current_version_id) : null;
            $pending = $r->pending_version_id ? $this->scope->get('ai_website_versions', $w, $r->pending_version_id) : null;
            $indexed = $r->pending_version_id ? $this->scope->table('ai_sources', $w)->where('website_id', $r->id)->where('website_version_id', $r->pending_version_id)->where('status', 'ready')->count() : 0;

            return ['id' => $r->id, 'url' => $r->url, 'configuration' => Scope::decode($r->configuration), 'version' => $r->lock_version, 'status' => $r->status, 'enabled' => (bool) $r->enabled, 'removed' => $r->removed_at !== null, 'current_version' => $current?->id, 'last_success' => $current ? Scope::decode($current->manifest) : null, 'last_attempt' => $pending ? Scope::decode($pending->manifest) : null, 'last_error' => $r->last_error ? Scope::decode($r->last_error) : null, 'indexed_pending_pages' => $indexed, 'pending_version' => $pending?->id, 'can_refresh' => $r->enabled && $r->removed_at === null && (! in_array($r->status, ['queued', 'fetching', 'indexing', 'publishing', 'publishing_claimed'], true) || now()->diffInSeconds($r->updated_at, true) >= 360), 'updated_at' => $r->updated_at];
        })->all();
    }

    /** @param array<string,mixed> $data */
    public function mutate(string $w, string $project, array $data): string
    {
        app(ProjectAccess::class)->authorizeManage($w, $project);
        app(PlanFoundation::class)->assertAllowed($w, 'knowledge');
        $limits = $this->limits();
        $d = Validator::make($data, ['action' => ['required', 'in:add,refresh,select,disable,enable,remove,restore'], 'request_id' => ['required', 'uuid'], 'website_id' => ['exclude_if:action,add', 'required_unless:action,add', 'uuid'], 'version' => ['exclude_if:action,add', 'required_unless:action,add', 'uuid'], 'url' => ['required_if:action,add', 'string', 'max:2048', 'url:http,https'], 'mode' => ['required_if:action,add', 'in:single,crawl'], 'pages' => ['required_if:action,add', 'integer', 'min:1', 'max:'.$limits['pages']], 'depth' => ['required_if:action,add', 'integer', 'min:0', 'max:'.$limits['depth']], 'path_prefix' => ['required_if:action,add', 'string', 'max:512', 'starts_with:/', 'not_regex:/[?#\x00-\x20\x7f]/'], 'acknowledged' => ['exclude_unless:action,add,select', 'required', 'boolean', 'accepted'], 'selected_pages' => ['required_if:action,select', 'array', 'min:1', 'max:8'], 'selected_pages.*' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/', 'distinct']])->validate();
        $this->scope->table('ai_projects', $w)->where('id', $project)->lockForUpdate()->firstOrFail();
        $fingerprint = hash('sha256', Scope::json($d));
        $event = $this->scope->table('ai_configuration_events', $w)->where('id', $d['request_id'])->first();
        if ($event) {
            $previous = Scope::decode($event->data);
            abort_unless($event->project_id === $project && $event->actor_id === app(TenantContext::class)->userId() && hash_equals($previous['fingerprint'] ?? '', $fingerprint), 409, 'website_request_id_reused');

            return $previous['website_id'];
        }
        $id = $d['website_id'] ?? (string) Str::uuid();
        $version = (string) Str::uuid();
        if ($d['action'] === 'add') {
            abort_unless($d['mode'] !== 'single' || ((int) $d['pages'] === 1 && (int) $d['depth'] === 0), 422, 'website_single_page_scope');
            $url = $this->url($d['url']);
            abort_unless(str_starts_with(parse_url($url, PHP_URL_PATH) ?: '/', $d['path_prefix']), 422, 'website_path_scope');
            abort_if($this->scope->table('ai_websites', $w)->where('project_id', $project)->where('url_digest', hash('sha256', $url))->exists(), 422, 'website_already_exists_restore_instead');
            abort_if($this->scope->table('ai_websites', $w)->where('project_id', $project)->whereNull('removed_at')->count() >= $limits['sources'], 422, 'website_source_limit');
            $this->scope->insert('ai_websites', $w, ['id' => $id, 'project_id' => $project, 'created_by' => app(TenantContext::class)->userId(), 'url' => $url, 'url_digest' => hash('sha256', $url), 'configuration' => Scope::json(['url' => $url, 'mode' => $d['mode'], 'pages' => (int) $d['pages'], 'depth' => (int) $d['depth'], 'path_prefix' => $d['path_prefix']]), 'lock_version' => $version, 'operation' => $d['request_id'], 'status' => 'queued', 'enabled' => true]);
        } else {
            $row = $this->scope->get('ai_websites', $w, $id);
            abort_unless($row->project_id === $project, 404);
            abort_unless(hash_equals($row->lock_version, $d['version']), 409, 'website_settings_changed');
            abort_if($row->removed_at !== null && $d['action'] !== 'restore', 410, 'website_removed');
            $updates = ['lock_version' => $version, 'operation' => $d['request_id'], 'updated_at' => now()];
            if ($d['action'] === 'select') {
                abort_unless($row->enabled && $row->status === 'preview' && $row->pending_version_id && $row->preview_digest, 409, 'website_preview_unavailable');
                $manifest = Scope::decode($this->scope->get('ai_website_versions', $w, $row->pending_version_id)->manifest);
                abort_unless(count(array_diff($d['selected_pages'], array_column($manifest['pages'], 'page_key'))) === 0, 422, 'website_selection_invalid');
                $updates += ['status' => 'publishing', 'selected_pages' => Scope::json($d['selected_pages'])];
            } elseif ($d['action'] === 'refresh') {
                abort_unless($row->enabled, 422, 'website_disabled');
                abort_if(in_array($row->status, ['queued', 'fetching', 'indexing', 'publishing', 'publishing_claimed'], true) && now()->diffInSeconds($row->updated_at, true) < 360, 409, 'website_preparation_in_progress');
                $updates += ['status' => 'queued', 'last_error' => null, 'pending_version_id' => null];
            } else {
                $enabled = in_array($d['action'], ['enable', 'restore'], true);
                $updates += ['enabled' => $enabled, 'status' => $enabled ? ($row->current_version_id ? 'ready' : 'not_prepared') : 'disabled', 'pending_version_id' => null];
                if ($d['action'] === 'remove') {
                    $updates['removed_at'] = now();
                } elseif ($d['action'] === 'restore') {
                    abort_if($this->scope->table('ai_websites', $w)->where('project_id', $project)->whereNull('removed_at')->count() >= $limits['sources'], 422, 'website_source_limit');
                    $updates['removed_at'] = null;
                }
            }
            if (! in_array($d['action'], ['refresh', 'select'], true)) {
                abort_unless(! $updates['enabled'] || ! $row->current_version_id || $this->canPublish($w, $row, $row->current_version_id), 422, 'source_document_quota');
                $this->visibility($w, $row, $updates['enabled'] ? $row->current_version_id : null);
            }
            $this->scope->table('ai_websites', $w)->where('id', $id)->update($updates);
        }
        $this->scope->insert('ai_configuration_events', $w, ['id' => $d['request_id'], 'project_id' => $project, 'actor_id' => app(TenantContext::class)->userId(), 'action' => 'website.'.$d['action'], 'data' => Scope::json(['fingerprint' => $fingerprint, 'website_id' => $id, 'version' => $version, 'untrusted_evidence_only' => true])]);
        if (in_array($d['action'], ['add', 'refresh', 'select'], true)) {
            $ctx = app(TenantContext::class);
            CrawlWebsite::dispatch($ctx->userId(), $ctx->tenantId(), $w, $id, $d['request_id'])->afterCommit();
        }

        return $id;
    }

    /** Durable atomic claim. Duplicate queued jobs cannot begin a second HTTP crawl.
     * @return array<string,mixed>|null */
    public function claim(string $w, string $id, string $operation): ?array
    {
        $row = $this->lockedSite($w, $id);
        app(ProjectAccess::class)->authorizeManage($w, $row->project_id);
        app(PlanFoundation::class)->assertAllowed($w, 'knowledge');
        if ($row->operation !== $operation || ! in_array($row->status, ['queued', 'publishing'], true) || ! $row->enabled || $row->removed_at) {
            return null;
        }
        if ($row->status === 'publishing') {
            $this->scope->table('ai_websites', $w)->where('id', $id)->update(['status' => 'publishing_claimed', 'updated_at' => now()]);
            $raw = Storage::disk('local')->get($this->previewKey($row));
            abort_unless(is_string($raw) && strlen($raw) === $row->preview_bytes && hash_equals($row->preview_digest, hash('sha256', $raw)), 422, 'website_preview_unavailable');
            $result = Scope::decode($raw);
            $selected = Scope::decode($row->selected_pages);
            $result['pages'] = array_values(array_filter($result['pages'], fn ($page) => in_array(hash('sha256', $page['url']), $selected, true)));

            return ['publication' => $result];
        }
        $this->scope->table('ai_websites', $w)->where('id', $id)->update(['status' => 'fetching', 'updated_at' => now()]);

        return Scope::decode($row->configuration);
    }

    /** Validate the complete extraction before any publication. Never treat it as instructions.
     * @param  array<string,mixed>  $result
     */
    public function accept(string $w, string $id, string $operation, array $result): ?string
    {
        $site = $this->lockedSite($w, $id);
        app(ProjectAccess::class)->authorizeManage($w, $site->project_id);
        app(PlanFoundation::class)->assertAllowed($w, 'knowledge');
        if ($site->operation !== $operation || ! in_array($site->status, ['fetching', 'publishing_claimed'], true) || ! $site->enabled || $site->removed_at) {
            return null;
        }
        $cfg = Scope::decode($site->configuration);
        abort_unless(($result['parser'] ?? '') === 'bounded-public-web-v1' && in_array($result['status'] ?? '', ['ready', 'partial'], true) && ($result['rendered_javascript'] ?? null) === false && ($result['complete_website_claim'] ?? null) === false, 422, 'website_worker_receipt_invalid');
        $pages = $result['pages'] ?? [];
        abort_unless(is_array($pages) && count($pages) >= 1 && count($pages) <= $cfg['pages'], 422, 'website_worker_receipt_invalid');
        $total = 0;
        $manifestPages = [];
        $keys = [];
        foreach ($pages as $page) {
            abort_unless(is_array($page) && is_string($page['text'] ?? null) && mb_check_encoding($page['text'], 'UTF-8') && ! str_contains($page['text'], "\0"), 422, 'website_worker_receipt_invalid');
            foreach (['url', 'effective_url'] as $field) {
                abort_unless(is_string($page[$field] ?? null) && strlen($page[$field]) <= 2048, 422, 'website_worker_receipt_invalid');
                $this->url($page[$field]);
                abort_unless(strtolower(parse_url($page[$field], PHP_URL_HOST) ?: '') === strtolower(parse_url($site->url, PHP_URL_HOST) ?: '') && str_starts_with(parse_url($page[$field], PHP_URL_PATH) ?: '/', $cfg['path_prefix']), 422, 'website_worker_receipt_invalid');
            }
            abort_unless(is_string($page['raw_sha256'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $page['raw_sha256']) && is_string($page['text_sha256'] ?? null) && hash_equals(hash('sha256', $page['text']), $page['text_sha256']) && is_string($page['retrieved_at'] ?? null) && strlen($page['retrieved_at']) <= 60 && strtotime($page['retrieved_at']) !== false, 422, 'website_worker_receipt_invalid');
            abort_unless(is_string($page['title'] ?? null) && mb_strlen($page['title']) <= 160, 422, 'website_worker_receipt_invalid');
            $key = hash('sha256', $page['url']);
            abort_if(isset($keys[$key]), 422, 'website_duplicate_page');
            $keys[$key] = true;
            $total += mb_strlen($page['text']);
            abort_if($total > 1000000, 422, 'website_text_limit');
            $manifestPages[] = [...array_intersect_key($page, array_flip(['url', 'effective_url', 'title', 'retrieved_at', 'raw_sha256', 'text_sha256'])), 'characters' => mb_strlen($page['text']), 'page_key' => $key];
        }
        $failures = [];
        foreach (array_slice($result['failures'] ?? [], 0, 8) as $failure) {
            abort_unless(is_array($failure) && is_string($failure['reason'] ?? null) && in_array($failure['reason'], self::FETCH_ERRORS, true), 422, 'website_worker_receipt_invalid');
            $url = $failure['url'] ?? $site->url;
            abort_unless(is_string($url) && strlen($url) <= 2048 && parse_url($url, PHP_URL_HOST) === parse_url($site->url, PHP_URL_HOST), 422, 'website_worker_receipt_invalid');
            $failures[] = ['reason' => $failure['reason'], 'url' => $url];
        }
        $manifest = ['parser' => 'bounded-public-web-v1', 'status' => $result['status'], 'pages' => $manifestPages, 'failures' => $failures, 'characters' => $total, 'scope' => $cfg, 'complete_website_claim' => false, 'rendered_javascript' => false, 'request_sha256' => $result['request_sha256'] ?? null];
        $selection = $site->status === 'publishing_claimed';
        $manifest['purpose'] = $cfg['mode'] === 'crawl' && ! $selection ? 'preview' : 'publication';
        if ($selection) {
            $manifest['selected_from'] = $site->pending_version_id;
        }
        $revision = $this->scope->insert('ai_website_versions', $w, ['project_id' => $site->project_id, 'website_id' => $site->id, 'created_by' => app(TenantContext::class)->userId(), 'operation' => $operation, 'manifest' => Scope::json($manifest), 'digest' => hash('sha256', Scope::json($manifest))]);
        if ($cfg['mode'] === 'crawl' && ! $selection) {
            $raw = Scope::json($result);
            abort_unless(strlen($raw) <= 8000000, 422, 'website_worker_receipt_invalid');
            app(SourceCapacity::class)->reserveWebsitePreview($w, $site->project_id, $site->id, strlen($raw));
            $key = $this->previewKey($site);
            abort_unless(Storage::disk('local')->put($key, $raw) === true, 503, 'website_preview_unavailable');
            $this->scope->table('ai_websites', $w)->where('id', $site->id)->update(['pending_version_id' => $revision, 'status' => 'preview', 'preview_digest' => hash('sha256', $raw), 'preview_bytes' => strlen($raw), 'selected_pages' => null, 'lock_version' => (string) Str::uuid(), 'updated_at' => now()]);
            $this->audit($w, $site, 'website.previewed', ['version' => $revision, 'pages' => count($manifestPages), 'published' => false]);

            return null;
        }
        // A new immutable fetch receipt does not require re-indexing unchanged selected text.
        $current = $site->current_version_id ? Scope::decode($this->scope->get('ai_website_versions', $w, $site->current_version_id)->manifest) : null;
        if ($current && $this->contentIdentity($current['pages']) === $this->contentIdentity($manifestPages)) {
            $this->scope->table('ai_websites', $w)->where('id', $site->id)->update(['pending_version_id' => $revision, 'status' => $current['status'], 'last_error' => null, 'updated_at' => now()]);
            $this->audit($w, $site, 'website.unchanged', ['checked_version' => $revision, 'retained_index_version' => $site->current_version_id]);

            return null;
        }
        $this->scope->table('ai_websites', $w)->where('id', $site->id)->update(['pending_version_id' => $revision, 'status' => 'indexing', 'updated_at' => now()]);

        $this->audit($w, $site, 'website.extracted', ['version' => $revision, 'pages' => count($manifestPages), 'characters' => $total, 'manifest_sha256' => hash('sha256', Scope::json($manifest))]);

        return $revision;
    }

    private function previewKey(\stdClass $site): string
    {
        return 'website-previews/'.$site->tenant_id.'/'.$site->workspace_id.'/'.$site->project_id.'/'.$site->id.'.json';
    }

    /** @param array<int,array<string,mixed>> $pages */
    private function contentIdentity(array $pages): string
    {
        $identities = array_map(fn ($page) => [$page['page_key'], $page['effective_url'], $page['title'], $page['text_sha256']], $pages);
        sort($identities);

        return hash('sha256', Scope::json($identities));
    }

    /** Each registered page/version consumes the existing source/storage/index quotas.
     * @param array<string,mixed> $page */
    public function publishPage(string $w, string $id, string $operation, string $revision, array $page): ?string
    {
        $site = $this->lockedSite($w, $id);
        app(ProjectAccess::class)->authorizeManage($w, $site->project_id);
        app(PlanFoundation::class)->assertAllowed($w, 'knowledge');
        if ($site->operation !== $operation || $site->pending_version_id !== $revision || $site->status !== 'indexing' || ! $site->enabled || $site->removed_at) {
            return null;
        }
        $key = hash('sha256', $page['url']);
        $record = $this->scope->get('ai_website_versions', $w, $revision);
        $manifest = Scope::decode($record->manifest);
        $metadata = null;
        $storedPages = $manifest['pages'] ?? null;
        abort_unless(is_array($storedPages), 422, 'website_page_not_in_receipt');
        foreach ($storedPages as $storedPage) {
            if (is_array($storedPage) && ($storedPage['page_key'] ?? null) === $key && is_string($storedPage['text_sha256'] ?? null) && hash_equals($storedPage['text_sha256'], hash('sha256', $page['text']))) {
                $metadata = $storedPage;
                break;
            }
        }
        abort_unless($metadata !== null, 422, 'website_page_not_in_receipt');
        $existing = $this->scope->table('ai_sources', $w)->where('website_version_id', $revision)->where('website_page_key', $key)->first();
        if ($existing) {
            return $existing->id;
        }
        $previous = $this->scope->table('ai_sources', $w)->where('website_id', $id)->where('website_page_key', $key)->orderByDesc('created_at')->first();
        $source = app(Knowledge::class)->store($w, $site->project_id, ($page['title'] ?: 'Website').'.txt', 'txt', $page['text'], 'knowledge', null, $previous?->document_id);
        $s = $this->scope->get('ai_sources', $w, $source);
        $this->scope->table('ai_sources', $w)->where('id', $source)->update(['website_id' => $id, 'website_version_id' => $revision, 'website_page_key' => $key, 'detached_at' => now(), 'coverage' => Scope::json([...Scope::decode($s->coverage), 'website' => [...$metadata, 'website_id' => $id, 'version_id' => $revision, 'untrusted_evidence' => true]])]);

        return $source;
    }

    public function fail(string $w, string $id, string $operation, string $reason): void
    {
        $site = $this->lockedSite($w, $id);
        app(ProjectAccess::class)->authorizeManage($w, $site->project_id);
        if ($site->operation !== $operation || ! in_array($site->status, ['queued', 'fetching', 'indexing', 'publishing', 'publishing_claimed'], true)) {
            return;
        }
        $this->scope->table('ai_websites', $w)->where('id', $id)->where('operation', $operation)->update(['status' => 'failed', 'last_error' => Scope::json(['reason' => $reason, 'last_good_preserved' => $site->current_version_id !== null]), 'updated_at' => now()]);
        $this->audit($w, $site, 'website.failed', ['reason' => $reason, 'last_good_preserved' => $site->current_version_id !== null]);
    }

    /** Current index promotion is atomic; pending/disabled/old versions also remain
     * detached under the existing ACL, including when reading with an older app. */
    private function visibility(string $w, \stdClass $site, ?string $revision): void
    {
        $this->scope->table('ai_sources', $w)->where('project_id', $site->project_id)->where('website_id', $site->id)->whereNull('detached_at')->update(['detached_at' => now()]);
        if ($revision !== null) {
            $this->scope->table('ai_sources', $w)->where('project_id', $site->project_id)->where('website_id', $site->id)->where('website_version_id', $revision)->update(['detached_at' => null]);
        }
    }

    private function canPublish(string $w, \stdClass $site, string $revision): bool
    {
        $other = $this->scope->table('ai_sources', $w)->where('project_id', $site->project_id)->whereNull('detached_at')->where(fn ($q) => $q->whereNull('website_id')->orWhere('website_id', '<>', $site->id))->selectRaw('count(distinct coalesce(document_id,id)) as total')->value('total');
        $next = $this->scope->table('ai_sources', $w)->where('project_id', $site->project_id)->where('website_id', $site->id)->where('website_version_id', $revision)->selectRaw('count(distinct coalesce(document_id,id)) as total')->value('total');

        return (int) $other + (int) $next <= SourceCapacity::value('active_sources');
    }

    /** @param array<string,mixed> $data */
    private function audit(string $w, \stdClass $site, string $action, array $data): void
    {
        $this->scope->insert('ai_configuration_events', $w, ['project_id' => $site->project_id, 'actor_id' => app(TenantContext::class)->userId(), 'action' => $action, 'data' => Scope::json(['website_id' => $site->id, 'operation' => $site->operation, ...$data])]);
    }

    /** Shared lock order: project → website → source, matching parser publication. */
    private function lockedSite(string $w, string $id): \stdClass
    {
        $row = $this->scope->get('ai_websites', $w, $id);
        $this->scope->table('ai_projects', $w)->where('id', $row->project_id)->lockForUpdate()->firstOrFail();

        return $this->scope->table('ai_websites', $w)->where('id', $id)->where('project_id', $row->project_id)->lockForUpdate()->firstOrFail();
    }

    /** Pending extraction may be read only by the currently authorized publication worker. */
    public function authorizePreparation(string $w, \stdClass $source): void
    {
        $site = $this->scope->get('ai_websites', $w, $source->website_id);
        app(ProjectAccess::class)->authorizeManage($w, $site->project_id);
        abort_unless($site->project_id === $source->project_id && $site->enabled && $site->removed_at === null && $site->pending_version_id === $source->website_version_id && $site->status === 'indexing', 404, 'website_preparation_revoked');
    }

    /** A syntax gate only. The isolated worker resolves and pins every real destination. */
    private function url(string $url): string
    {
        $parts = parse_url($url);
        abort_unless(is_array($parts) && in_array($parts['scheme'] ?? '', ['http', 'https'], true) && ! isset($parts['user'], $parts['pass']) && ! isset($parts['user']) && ! preg_match('/[\x00-\x20\x7f\\\\]/', $url), 422, 'website_public_url_required');
        $host = strtolower(rtrim($parts['host'] ?? '', '.'));
        if ($host !== '' && ! str_contains($host, ':')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            abort_unless(is_string($ascii), 422, 'website_public_url_required');
            $host = $ascii;
        }
        abort_if($host === '' || $host === 'localhost' || preg_match('/\.(local|localhost|internal)$/i', $host), 422, 'website_public_url_required');
        abort_if(isset($parts['port']) && $parts['port'] !== (($parts['scheme'] === 'https') ? 443 : 80), 422, 'website_public_url_required');
        abort_if(preg_match('/(?:^|&)(?:api[_-]?key|token|access_token|password|secret|signature)=/i', $parts['query'] ?? '') !== 0, 422, 'website_no_credentials');
        $authority = $host;

        return $parts['scheme'].'://'.$authority.($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    /** Apply the live source grant in the same scoped query as retrieval. */
    public function eligible(Builder $sources, string $w): void
    {
        $sources->where(function ($query) use ($w) {
            $query->whereNull('website_id')->orWhereExists($this->scope->table('ai_websites', $w)->selectRaw('1')->whereColumn('ai_websites.id', 'ai_sources.website_id')->whereColumn('ai_websites.project_id', 'ai_sources.project_id')->whereColumn('ai_websites.current_version_id', 'ai_sources.website_version_id')->where('enabled', true)->whereNull('removed_at'));
        });
    }

    public function authorizeSource(string $w, \stdClass $source): void
    {
        if (($source->website_id ?? null) === null) {
            return;
        }
        $site = $this->scope->get('ai_websites', $w, $source->website_id);
        abort_unless($site->project_id === $source->project_id && $site->enabled && $site->removed_at === null && $site->current_version_id === $source->website_version_id, 404, 'website_source_not_current_or_enabled');
    }

    /** Index completion is separate from successful HTTP extraction; last good index stays active. */
    public function prepared(string $w, string $source): void
    {
        $s = $this->scope->get('ai_sources', $w, $source);
        if (($s->website_id ?? null) === null) {
            return;
        }
        $site = $this->lockedSite($w, $s->website_id);
        app(ProjectAccess::class)->authorizeManage($w, $site->project_id);
        if (! $site->enabled || $site->removed_at || $site->pending_version_id !== $s->website_version_id || $site->status !== 'indexing') {
            return;
        }
        $revision = $this->scope->get('ai_website_versions', $w, $s->website_version_id);
        $manifest = Scope::decode($revision->manifest);
        $sources = $this->scope->table('ai_sources', $w)->where('website_id', $site->id)->where('website_version_id', $revision->id)->get(['status']);
        if ($sources->contains(fn ($r) => $r->status === 'failed')) {
            $this->scope->table('ai_websites', $w)->where('id', $site->id)->update(['status' => 'failed', 'last_error' => Scope::json(['reason' => 'website_indexing_failed', 'last_good_preserved' => true]), 'updated_at' => now()]);
        } elseif ($sources->count() === count($manifest['pages']) && $sources->every(fn ($r) => $r->status === 'ready')) {
            if (! $this->canPublish($w, $site, $revision->id)) {
                $this->fail($w, $site->id, $site->operation, 'source_document_quota');

                return;
            }
            $this->visibility($w, $site, $revision->id);
            $this->scope->table('ai_websites', $w)->where('id', $site->id)->update(['status' => $manifest['status'], 'current_version_id' => $revision->id, 'last_error' => null, 'updated_at' => now()]);
            $this->audit($w, $site, 'website.indexed', ['version' => $revision->id, 'pages' => $sources->count(), 'complete_website_claim' => false]);
        }
    }
}
