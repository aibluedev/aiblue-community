<?php

namespace App\Platform\Connectors;

use App\Contracts\OfficialConnectorCatalog;
use App\Platform\AI\Knowledge;
use App\Platform\AI\ProjectAccess;
use App\Platform\AI\Scope;
use App\Platform\Identity\PlanFoundation;
use App\Platform\Modules\CustomerToolPlans;
use App\Platform\Products\Storefront;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Community connector actions. Public ingestion is Knowledge::store, not a second index. */
final class Connectors
{
    public function __construct(private Scope $scope, private Providers $providers) {}

    /** @return list<array<string,mixed>> */
    public function catalog(): array
    {
        return [
            ['id' => 'google_drive', 'name' => 'Google Drive', 'category' => 'documents', 'description' => 'connectors.drive_description', 'license' => 'included', 'planned' => false, 'configured' => $this->providers->configured('google_drive')],
            ['id' => 'github', 'name' => 'GitHub', 'category' => 'development', 'description' => 'connectors.github_description', 'license' => 'included', 'planned' => false, 'configured' => $this->providers->configured('github')],
            ['id' => 'google_calendar', 'name' => 'Google Calendar', 'nameKey' => 'connectors.calendar_name', 'category' => 'collaboration', 'description' => 'connectors.calendar_description', 'license' => 'commercial', 'planned' => true, 'configured' => false],
            ['id' => 'notion', 'name' => 'Notion', 'category' => 'documents', 'description' => 'connectors.notion_description', 'license' => 'commercial', 'planned' => true, 'configured' => false],
            ['id' => 'slack', 'name' => 'Slack', 'category' => 'collaboration', 'description' => 'connectors.slack_description', 'license' => 'commercial', 'planned' => true, 'configured' => false],
            // Public discovery is not evidence of an installed, enabled or licensed package.
            ['id' => 'gmail', 'name' => 'Gmail', 'module_id' => 'official.connector.gmail', 'category' => 'collaboration', 'description' => 'connectors.gmail_description', 'permission' => 'connectors.gmail_permission', 'license' => 'commercial', 'planned' => false, 'configured' => false, 'available_to_customer' => false, 'can_open' => false, 'show_purchase' => false, 'connection_status' => 'package_unavailable'],
        ];
    }

    /** @return list<array{provider:string,project:string,href:string}> */
    public function personalOverviewLinks(string $workspace): array
    {
        $projects = $this->scope->table('ai_projects', $workspace)->whereNull('archived_at')->select('id', 'name');
        $root = '/tenants/'.app(TenantContext::class)->tenantId().'/workspaces/'.$workspace.'/projects/';

        // The local connection state is enough to provide a shortcut without contacting the connector.
        return array_values($this->scope->table('connector_accounts', $workspace)
            ->joinSub($projects, 'visible', 'visible.id', '=', 'connector_accounts.project_id')
            ->where('connector_accounts.status', 'connected')
            ->whereIn('connector_accounts.provider', ['google_drive', 'github'])
            ->distinct()->orderBy('visible.name')->orderBy('visible.id')->orderBy('connector_accounts.provider')
            ->limit(6)->get(['visible.name', 'visible.id', 'connector_accounts.provider'])
            ->filter(fn ($row) => app(CustomerToolPlans::class)->allowed($row->provider, $workspace, $row->id))
            ->map(fn ($row) => [
                'provider' => (string) $row->provider, 'project' => (string) $row->name, 'href' => $root.$row->id.'/connectors',
            ])->all());
    }

    /** Public callback/configuration presence only. Never return client credentials.
     * @return list<array{provider:string,configured:bool,callback:?string}> */
    public function setup(string $w, string $p): array
    {
        app(ProjectAccess::class)->authorizeManage($w, $p);

        return array_map(function ($provider) use ($w, $p) {
            try {
                $callback = $this->callbackUrl($w, $p, $provider);
            } catch (HttpException) {
                $callback = null;
            }

            return ['provider' => $provider, 'configured' => $this->providers->configured($provider), 'callback' => $callback];
        }, ['google_drive', 'github']);
    }

    /** @return array<string,mixed> */
    public function listing(string $w, string $p): array
    {
        $project = $this->scope->get('ai_projects', $w, $p);
        $manage = app(ProjectAccess::class)->canManage($w, $p);
        $allowedProviders = $this->allowedProviders($w, $p);
        $originSupported = true;
        try {
            $this->callbackUrl($w, $p, 'github');
        } catch (HttpException) {
            $originSupported = false;
        }
        $catalog = array_map(fn ($entry) => [
            ...$entry,
            'configured' => $entry['configured'] && $originSupported,
            'plan_allowed' => $entry['license'] !== 'included' || in_array($entry['id'], $allowedProviders, true),
        ], $this->catalog());
        foreach (app(OfficialConnectorCatalog::class)->entries($w, $p) as $official) {
            abort_unless(in_array($official['id'] ?? '', ['google_calendar', 'notion', 'slack', 'gmail'], true) && ($official['license'] ?? '') === 'commercial', 500);
            foreach ($catalog as &$entry) {
                if ($entry['id'] === $official['id']) {
                    $entry = $official;
                }
            }
            unset($entry);
        }
        $storefront = app(Storefront::class);
        $showOffers = $storefront->hostedTier() === null && app(TenantContext::class)->canManage() && $storefront->installationOperator(auth()->user());
        $accounts = $this->scope->table('connector_accounts', $w)->where('project_id', $p)->whereIn('provider', ['google_drive', 'github'])->get();
        if (! $showOffers) {
            if (! $manage) {
                $accounts = $accounts->where('status', 'connected');
                $enabledProviders = $accounts->pluck('provider')->all();
                $catalog = array_values(array_filter($catalog, fn ($entry) => $entry['license'] !== 'included' || in_array($entry['id'], $enabledProviders, true)));
            }
            $catalog = array_values(array_filter($catalog, fn ($entry) => $entry['license'] === 'included' || ($entry['available_to_customer'] ?? false)));
            $catalog = array_map(function ($entry) {
                unset($entry['entitlement']);
                $entry['license'] = 'included';

                return $entry;
            }, $catalog);
        }

        $accounts = $manage ? $accounts : $accounts->whereIn('provider', $allowedProviders);

        return ['project' => ['id' => $p, 'name' => $project->name], 'canManage' => $manage, 'marketplaceAvailable' => $showOffers, 'catalog' => $catalog, 'accounts' => $accounts->values()->map(function ($a) use ($w, $manage, $allowedProviders) {
            $status = $a->status;
            $allowed = in_array($a->provider, $allowedProviders, true);
            if ($manage && $allowed && $status === 'connected') {
                try {
                    $token = $this->token($w, $a);
                    $selection = array_values(Scope::decode($a->selection));
                    if ($a->provider === 'google_drive' && isset($selection[0])) {
                        $this->providers->driveMeta($token, $selection[0]['id']);
                    } elseif ($a->provider === 'github') {
                        $installations = $this->providers->installations($token, 1);
                        if ($installations['items'] === []) {
                            $status = 'installation_required';
                        }
                    }
                } catch (ConnectorFailure $e) {
                    $status = match ($e->getMessage()) {
                        'connector_expired' => 'expired',
                        'connector_unavailable', 'connector_request_limit' => 'unavailable',
                        'connector_content_limit', 'connector_content_unsupported', 'connector_content_excluded' => 'connected',
                        default => 'authorization_required',
                    };
                }
            }

            return ['id' => $a->id, 'provider' => $a->provider, 'status' => $status, 'selection' => $manage && $allowed ? Scope::decode($a->selection) : [], 'items' => $allowed ? $this->scope->table('connector_items', $w)->where('account_id', $a->id)->get(['id', 'source_id', 'enabled'])->map(function ($i) use ($w) {
                $s = $i->source_id ? $this->scope->get('ai_sources', $w, $i->source_id) : null;
                $coverage = $s ? Scope::decode($s->coverage) : [];
                $reason = $coverage['reason'] ?? null;
                $unsupported = $s?->status === 'failed' && in_array($reason, ['active_pdf_not_supported', 'encrypted_or_invalid_pdf', 'pdf_structure_unverifiable', 'invalid_unsupported_or_parser_limit', 'word_encrypted_not_supported', 'word_active_or_external_content', 'word_invalid_or_oversized_package', 'word_invalid_format', 'connector_content_excluded'], true);

                return ['id' => $i->id, 'name' => $s?->name, 'source_id' => $i->source_id, 'enabled' => (bool) $i->enabled, 'status' => $unsupported ? 'unsupported' : $s?->status,
                    'unread_pages' => count($coverage['missing_text_pages'] ?? []), 'provenance' => $coverage['connector'] ?? null];
            })->all() : []];
        })->all()];
    }

    public function begin(string $w, string $p, string $provider, string $session): string
    {
        app(ProjectAccess::class)->authorizeManage($w, $p);
        abort_unless($this->providers->configured($provider), 422, 'connector_setup_required');
        // Keep the offset because the installation and PostgreSQL can use different time zones.
        $now = now();
        abort_if($this->scope->table('connector_oauth_states', $w)->where('project_id', $p)->where('expires_at', '>', $now->toIso8601String())->whereNull('consumed_at')->count() >= 5, 429);
        $state = Str::random(64);
        $verifier = Str::random(96);
        $this->scope->insert('connector_oauth_states', $w, ['project_id' => $p, 'provider' => $provider, 'created_by' => app(TenantContext::class)->userId(), 'state_hash' => hash('sha256', $state), 'session_hash' => hash('sha256', $session), 'verifier' => Crypt::encryptString($verifier), 'expires_at' => $now->addMinutes(10)->toIso8601String()]);

        return $this->providers->authorization($provider, $this->callbackUrl($w, $p, $provider), $state, $verifier);
    }

    public function callbackUrl(string $w, string $p, string $provider): string
    {
        // APP_URL is operator configuration; never construct a callback from Host or input URLs.
        $origin = rtrim((string) config('app.url'), '/');
        abort_unless(str_starts_with($origin, 'https://') || (app()->environment('local', 'testing') && str_starts_with($origin, 'http://localhost')), 422, 'connector_setup_required');

        return $origin.'/tenants/'.app(TenantContext::class)->tenantId().'/workspaces/'.$w.'/projects/'.$p.'/connectors/oauth/'.$provider.'/callback';
    }

    /** A failed exchange still consumes state. Return a safe outcome so tenant transaction commits.
     * @param array<string,mixed> $data
     * @return array<string,mixed> */
    public function complete(string $w, string $p, string $provider, string $session, array $data): array
    {
        app(ProjectAccess::class)->authorizeManage($w, $p);
        $row = $this->scope->table('connector_oauth_states', $w)->where('project_id', $p)->where('provider', $provider)->where('state_hash', hash('sha256', $data['state']))->lockForUpdate()->first();
        abort_unless($row && $row->created_by === app(TenantContext::class)->userId() && hash_equals($row->session_hash, hash('sha256', $session)) && $row->consumed_at === null && strtotime($row->expires_at) > time(), 403, 'connector_state_invalid');
        $this->scope->table('connector_oauth_states', $w)->where('id', $row->id)->update(['consumed_at' => now()->toIso8601String()]);
        try {
            if (isset($data['error']) || ! isset($data['code'])) {
                throw new ConnectorFailure('connector_authorization_required');
            }
            $credentials = $this->providers->exchange($provider, $this->callbackUrl($w, $p, $provider), $data['code'], Crypt::decryptString($row->verifier));
            $selection = [];
            if ($provider === 'google_drive') {
                $ids = array_values(array_unique(explode(',', $data['picked_file_ids'] ?? '')));
                if (count($ids) > 20 || $ids === ['']) {
                    throw new ConnectorFailure('connector_selection_invalid');
                }
                foreach ($ids as $id) {
                    $m = $this->providers->driveMeta($credentials['access_token'], $id);
                    $selection[] = ['id' => $id, 'name' => $m['name']];
                }
            } else {
                $this->providers->installations($credentials['access_token'], 1);
            }
            $this->scope->table('ai_projects', $w)->where('id', $p)->lockForUpdate()->firstOrFail();
            $account = $this->scope->table('connector_accounts', $w)->where('project_id', $p)->where('provider', $provider)->lockForUpdate()->first();
            $values = ['created_by' => app(TenantContext::class)->userId(), 'credentials' => Crypt::encryptString(Scope::json($credentials)), 'generation' => (string) Str::uuid(), 'selection' => Scope::json($selection), 'status' => 'connected', 'updated_at' => now()];
            if ($account) {
                // Reauthorization never silently republishes old selections/indexed copies.
                $this->scope->table('connector_items', $w)->where('account_id', $account->id)->update(['enabled' => false]);
                $this->scope->table('connector_accounts', $w)->where('id', $account->id)->update($values);
                $id = $account->id;
            } else {
                $id = $this->scope->insert('connector_accounts', $w, ['project_id' => $p, 'provider' => $provider, ...$values]);
            }
            $this->audit($w, $p, 'account.connected', ['account_id' => $id, 'provider' => $provider]);

            return ['account_id' => $id];
        } catch (ConnectorFailure $e) {
            return ['error' => $e->getMessage()];
        }
    }

    private function account(string $w, string $p, string $id): stdClass
    {
        $row = $this->scope->get('connector_accounts', $w, $id);
        abort_unless($row->project_id === $p, 404);

        return $row;
    }

    private function token(string $w, stdClass $a): string
    {
        app(CustomerToolPlans::class)->assertAllowed($a->provider, $w, $a->project_id);
        if ($a->status !== 'connected' || ! $a->credentials) {
            throw new ConnectorFailure('connector_authorization_required');
        }
        $allowed = DB::selectOne('SELECT public.platform_connector_delegate(?::uuid,?::uuid,?::uuid,?::bigint) AS allowed', [app(TenantContext::class)->tenantId(), $w, $a->project_id, $a->created_by])->allowed;
        if (! $allowed) {
            throw new ConnectorFailure('connector_authorization_required');
        }
        try {
            $credentials = Scope::decode(Crypt::decryptString($a->credentials));
        } catch (\Throwable) {
            throw new ConnectorFailure('connector_authorization_required');
        }
        if (($credentials['expires_at'] ?? 0) <= time()) {
            throw new ConnectorFailure('connector_expired');
        }

        return $credentials['access_token'];
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    public function browse(string $w, string $p, string $id, array $data): array
    {
        app(ProjectAccess::class)->authorizeManage($w, $p);
        $a = $this->account($w, $p, $id);
        $token = $this->token($w, $a);
        if ($a->provider === 'google_drive') {
            return ['items' => Scope::decode($a->selection), 'next_page' => null];
        }
        if ($data['kind'] === 'installations') {
            return $this->providers->installations($token, $data['page'] ?? 1);
        }
        if ($data['kind'] === 'repositories') {
            return $this->providers->repositories($token, $data['installation'], $data['page'] ?? 1);
        }
        $selection = $this->selectedRepository($a, $data['repository']);

        return ['items' => $this->providers->files($token, $selection, $data['path'] ?? ''), 'next_page' => null];
    }

    public function selectRepository(string $w, string $p, string $id, string $installation, string $repository): void
    {
        app(ProjectAccess::class)->authorizeManage($w, $p);
        $this->scope->table('ai_projects', $w)->where('id', $p)->lockForUpdate()->firstOrFail();
        $a = $this->account($w, $p, $id);
        abort_unless($a->provider === 'github', 422);
        $repo = $this->providers->repository($this->token($w, $a), $installation, $repository);
        $selected = Scope::decode($a->selection);
        $selected = array_values(array_filter($selected, fn ($s) => $s['repository'] !== $repository));
        abort_if(count($selected) >= 10, 422, 'connector_selection_limit');
        $selected[] = ['installation' => $installation, 'repository' => $repository, 'name' => $repo['name']];
        $this->scope->table('connector_accounts', $w)->where('id', $id)->update(['selection' => Scope::json($selected), 'updated_at' => now()]);
        $this->audit($w, $p, 'repository.selected', ['account_id' => $id, 'repository' => $repository]);
    }

    /** @return array<string,mixed> */
    private function selectedRepository(stdClass $a, string $repository): array
    {
        $selected = collect(Scope::decode($a->selection))->first(fn ($v) => $v['repository'] === $repository);
        if (! $selected) {
            throw new ConnectorFailure('connector_selection_invalid');
        }

        return $selected;
    }

    /** Explicit import is publication into one project. Existing plan and capacity checks apply.
     * @param array<string,mixed> $selection
     * @return array<string,mixed> */
    public function import(string $w, string $p, string $id, array $selection, bool $publish): array
    {
        app(ProjectAccess::class)->authorizeManage($w, $p);
        abort_unless($publish, 422, 'connector_publication_required');
        app(PlanFoundation::class)->assertAllowed($w, 'knowledge');
        $this->scope->table('ai_projects', $w)->where('id', $p)->lockForUpdate()->firstOrFail();
        $a = $this->account($w, $p, $id);
        $token = $this->token($w, $a);
        if ($a->provider === 'google_drive') {
            $file = collect(Scope::decode($a->selection))->first(fn ($s) => $s['id'] === ($selection['id'] ?? null));
            if (! $file) {
                throw new ConnectorFailure('connector_selection_invalid');
            }
            $selection = ['id' => $file['id']];
            $remote = $this->providers->driveFile($token, $file['id']);
        } else {
            $selection = [...$this->selectedRepository($a, $selection['repository'] ?? ''), 'path' => $selection['path'] ?? ''];
            $remote = $this->providers->githubFile($token, $selection);
        }
        $document = $a->provider === 'google_drive' && in_array($remote['extension'], ContentPolicy::DRIVE_DOCUMENTS, true);
        if (! $document) {
            ContentPolicy::bytes($remote['bytes']);
        }
        $key = hash('sha256', Scope::json($selection));
        $item = $this->scope->table('connector_items', $w)->where('account_id', $id)->where('remote_key', $key)->lockForUpdate()->first();
        if ($item && $item->source_id && $item->enabled && $item->generation === $a->generation) {
            $source = $this->scope->get('ai_sources', $w, $item->source_id);
            $sameRevision = ! $document || (Scope::decode($source->coverage)['connector']['revision'] ?? null) === $remote['revision'];
            if ($sameRevision && hash_equals($source->checksum, hash('sha256', $remote['bytes'])) && in_array($source->status, ['quarantined', 'processing', 'ready', 'partial'], true)) {
                return ['source_id' => $source->id, 'duplicate' => true];
            }
        }
        if (! $item) {
            abort_if($this->scope->table('connector_items', $w)->where('account_id', $id)->count() >= 20, 422, 'connector_selection_limit');
            $itemId = $this->scope->insert('connector_items', $w, ['project_id' => $p, 'account_id' => $id, 'remote_key' => $key, 'selection' => Scope::json($selection), 'generation' => $a->generation]);
        } else {
            $itemId = $item->id;
        }
        $sourceId = app(Knowledge::class)->store($w, $p, $remote['name'], $remote['extension'], $remote['bytes'], 'knowledge', null, $itemId);
        $provenance = ['provider' => $a->provider, 'account_id' => $id, 'item_id' => $itemId, 'revision' => $remote['revision'], 'url' => $remote['url'], 'imported_at' => now()->toIso8601String(), 'untrusted_evidence' => true];
        if ($document) {
            $provenance['file_id'] = $selection['id'];
        }
        $this->scope->table('ai_sources', $w)->where('id', $sourceId)->update(['connector_item_id' => $itemId, 'coverage' => Scope::json(['parser' => 'pending', 'connector' => $provenance, 'malware_scan' => 'not_available'])]);
        $this->scope->table('connector_items', $w)->where('id', $itemId)->update(['source_id' => $sourceId, 'enabled' => true, 'generation' => $a->generation, 'updated_at' => now()]);
        $this->audit($w, $p, 'source.imported', ['account_id' => $id, 'item_id' => $itemId, 'source_id' => $sourceId]);

        return ['source_id' => $sourceId, 'duplicate' => false];
    }

    /** @return array<string,mixed> */
    public function refresh(string $w, string $p, string $account, string $item, bool $publish): array
    {
        app(ProjectAccess::class)->authorizeManage($w, $p);
        $i = $this->scope->get('connector_items', $w, $item);
        abort_unless($i->project_id === $p && $i->account_id === $account, 404);

        return $this->import($w, $p, $account, Scope::decode($i->selection), $publish);
    }

    public function disconnect(string $w, string $p, string $id): void
    {
        app(ProjectAccess::class)->authorizeManage($w, $p);
        $this->scope->table('ai_projects', $w)->where('id', $p)->lockForUpdate()->firstOrFail();
        $this->account($w, $p, $id);
        $this->scope->table('connector_accounts', $w)->where('id', $id)->update(['status' => 'disconnected', 'credentials' => null, 'selection' => '[]', 'generation' => (string) Str::uuid(), 'updated_at' => now()]);
        $this->scope->table('connector_items', $w)->where('account_id', $id)->update(['enabled' => false, 'updated_at' => now()]);
        $this->audit($w, $p, 'account.disconnected', ['account_id' => $id]);
    }

    /** Filter superseded/disconnected local copies before lexical ranking. Live
     * provider grants are additionally checked on each selected source. */
    public function eligible(Builder $sources, string $w, string $project): void
    {
        $providers = $this->allowedProviders($w, $project);
        $sources->where(function ($q) use ($w, $providers) {
            $q->whereNull('connector_item_id')->orWhereExists($this->scope->table('connector_items', $w)->selectRaw('1')
                ->join('connector_accounts', 'connector_accounts.id', '=', 'connector_items.account_id')
                ->whereColumn('connector_items.id', 'ai_sources.connector_item_id')
                ->whereColumn('connector_items.project_id', 'ai_sources.project_id')
                ->whereColumn('connector_items.source_id', 'ai_sources.id')
                ->whereColumn('connector_items.generation', 'connector_accounts.generation')
                ->whereIn('connector_accounts.provider', $providers)
                ->where('connector_items.enabled', true)->where('connector_accounts.status', 'connected'));
        });
    }

    /** @return list<string> */
    private function allowedProviders(string $workspace, string $project): array
    {
        $plans = app(CustomerToolPlans::class);

        return array_values(array_filter(['google_drive', 'github'], fn ($provider) => $plans->allowed($provider, $workspace, $project)));
    }

    /** All byte reads, parser/index workers, memory provenance and frozen dispatch
     * pass Knowledge::source again. No positive cross-request authorization cache. */
    public function authorizeSource(string $w, stdClass $source): void
    {
        if (($source->connector_item_id ?? null) === null) {
            return;
        }
        $i = $this->scope->get('connector_items', $w, $source->connector_item_id);
        $a = $this->account($w, $source->project_id, $i->account_id);
        if ($i->project_id !== $source->project_id || ! $i->enabled || $i->source_id !== $source->id || $i->generation !== $a->generation) {
            throw new ConnectorFailure('connector_source_inactive');
        }
        $token = $this->token($w, $a);
        $selection = Scope::decode($i->selection);
        if ($a->provider === 'google_drive') {
            if (! collect(Scope::decode($a->selection))->contains(fn ($v) => $v['id'] === $selection['id'])) {
                throw new ConnectorFailure('connector_selection_invalid');
            }
            $meta = $this->providers->driveMeta($token, $selection['id']);
            if (isset(ContentPolicy::DRIVE_DOCUMENTS[$source->mime])) {
                $captured = Scope::decode($source->coverage)['connector'] ?? [];
                if (($captured['file_id'] ?? null) !== $selection['id'] || ($captured['revision'] ?? null) !== (string) ($meta['version'] ?? '')
                    || $source->mime !== $meta['mimeType'] || (isset($meta['sha256Checksum']) && $meta['sha256Checksum'] !== $source->checksum)) {
                    throw new ConnectorFailure('connector_source_changed');
                }
            }
        } else {
            $this->selectedRepository($a, $selection['repository']);
            $this->providers->githubFile($token, $selection, false);
        }
    }

    /** Safe, durable UI diagnostic. Never surface provider body or credentials.
     * @param array<string,mixed> $meta */
    private function audit(string $w, string $p, string $action, array $meta): void
    {
        $this->scope->insert('ai_configuration_events', $w, ['project_id' => $p, 'actor_id' => app(TenantContext::class)->userId(), 'action' => 'connector.'.$action, 'data' => Scope::json($meta)]);
    }
}
