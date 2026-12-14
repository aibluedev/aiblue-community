<?php

namespace App\Platform\Localization;

use App\Platform\AI\Scope;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Identity\ManagementEvents;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Installation-wide UI data only. Draft access always requires installation authority. */
final class LanguagePacks
{
    /** @var array<string,array<string,mixed>>|null */
    private ?array $metadata = null;

    /** @var array<string,array<string,mixed>> */
    private array $runtime = [];

    public function __construct(private CatalogRegistry $registry, private PackFormat $format) {}

    /** @return array<string,array<string,mixed>> */
    public function installed(): array
    {
        if ($this->metadata !== null) {
            return $this->metadata;
        }
        $all = $this->registry->shipped();
        try {
            if (Schema::hasTable('language_packs')) {
                foreach (DB::table('language_packs')->orderBy('locale')->limit(100)->get() as $row) {
                    $all[$row->locale] = [...($all[$row->locale] ?? []), 'locale' => $row->locale, 'native_name' => $row->native_name, 'direction' => $row->direction, 'fallback' => $row->fallback, 'enabled' => $row->enabled, 'version' => $row->version, 'draft_id' => $row->draft_id, 'published_id' => $row->published_id];
                }
            }
        } catch (QueryException) {
            // Composer/setup can translate shipped labels before a database exists.
            // Authentication, private data and all configuration writes still fail normally.
        }

        $all['en']['enabled'] = true;

        return $this->metadata = $all;
    }

    /** @return list<array<string,mixed>> */
    public function enabled(): array
    {
        return array_values(array_map(fn ($m) => array_intersect_key($m, array_flip(['locale', 'native_name', 'direction'])), array_filter($this->installed(), fn ($m) => $m['enabled'])));
    }

    private ?string $default = null;

    public function defaultLocale(): string
    {
        if ($this->default !== null) {
            return $this->default;
        }
        $value = config('localization.default_locale', 'pt_BR');
        try {
            if (Schema::hasTable('language_preferences')) {
                $value = DB::table('language_preferences')->where('id', 1)->value('default_locale');
            }
        } catch (QueryException) {
            // Public shipped-label fallback only; never a fallback for authorization.
        }

        return $this->default = isset($this->installed()[$value]) && $this->installed()[$value]['enabled'] ? $value : 'en';
    }

    public function resolve(?string $preference): string
    {
        return $preference && ($this->installed()[$preference]['enabled'] ?? false) ? $preference : $this->defaultLocale();
    }

    /** @return array<string,mixed> */
    private function version(string $locale, string $id): array
    {
        $row = DB::table('language_pack_versions')->where('locale', $locale)->where('id', $id)->firstOrFail();
        abort_unless(hash_equals($row->sha256, hash('sha256', $row->pack)), 409, 'language_version_integrity');

        return $this->format->decode($row->pack);
    }

    /** @return array<string,mixed> */
    private function pack(string $locale, bool $draft = false): array
    {
        $meta = $this->installed()[$locale] ?? null;
        abort_unless($meta !== null, 404);
        $id = $draft ? ($meta['draft_id'] ?? $meta['published_id'] ?? null) : ($meta['published_id'] ?? null);
        if ($id) {
            return $this->version($locale, $id);
        }

        return $this->registry->base($locale) ?? ['schema_version' => 1, 'catalog_version' => 1, ...array_intersect_key($meta, array_flip(['locale', 'native_name', 'direction', 'fallback'])), 'messages' => [], 'source_hashes' => []];
    }

    public function projectionKey(string $requested): string
    {
        $metadata = array_map(static fn ($pack) => array_intersect_key($pack, array_flip([
            'locale', 'native_name', 'direction', 'enabled', 'fallback', 'published_id', 'sha256',
        ])), $this->installed());
        $scope = [config('app.url'), config('ai.installation_id'), $requested, $this->defaultLocale(), $this->registry->revision(), $metadata];

        return 'localization-v1-'.hash('sha256', Scope::json($scope));
    }

    /** @return array<string,mixed> */
    public function projection(string $requested): array
    {
        $locale = $this->resolve($requested);
        $key = $this->projectionKey($locale);
        if (isset($this->runtime[$key])) {
            return $this->runtime[$key];
        }
        // The setup path also translates before a persistent cache is configured.
        $build = fn () => $this->buildProjection($locale);
        if (in_array(config('cache.default'), ['redis', 'file', 'array'], true)) {
            return $this->runtime[$key] = Cache::remember($key, 3600, $build);
        }

        return $this->runtime[$key] = $build();
    }

    /** @return array<string,mixed> */
    private function buildProjection(string $locale): array
    {
        $chain = $seen = [];
        $visit = function (?string $code) use (&$visit, &$chain, &$seen): void {
            if (! $code || isset($seen[$code]) || ! ($this->installed()[$code]['enabled'] ?? false)) {
                return;
            }
            $seen[$code] = true;
            $chain[] = $code;
            $visit($this->installed()[$code]['fallback'] ?? null);
        };
        $visit($locale);
        $visit($this->defaultLocale());
        $visit('en');
        $sources = $this->registry->sources();
        $messages = $sources;
        $review = [];
        foreach (array_reverse($chain) as $code) {
            // Overrides and the same-language shipped base remain separate. An
            // incomplete override never erases a maintained base translation.
            $base = $this->registry->base($code);
            $published = $this->installed()[$code]['published_id'] ?? null;
            $packs = array_filter([$base, $published ? $this->version($code, $published) : null]);
            foreach ($packs as $pack) {
                foreach ($pack['messages'] as $ns => $values) {
                    foreach ($values as $key => $value) {
                        if (! isset($sources[$ns][$key]) || trim($value) === '') {
                            continue;
                        }
                        try {
                            $this->format->message($value, $sources[$ns][$key]);
                        } catch (InvalidArgumentException) {
                            $review[] = $ns.'.'.$key;

                            continue; // A changed source variable must not break login/UI.
                        }
                        $messages[$ns][$key] = $value;
                        if (($pack['source_hashes'][$ns][$key] ?? '') !== hash('sha256', $sources[$ns][$key])) {
                            $review[] = $ns.'.'.$key;
                        }
                    }
                }
            }
        }
        $data = ['locale' => $locale, 'direction' => $this->installed()[$locale]['direction'], 'messages' => $messages, 'aliases' => $this->registry->aliases(), 'languages' => $this->enabled(), 'review_count' => count(array_unique($review))];
        $data['version'] = hash('sha256', Scope::json($data));

        return $data;
    }

    /** @param array<string,mixed> $candidate */
    private function graph(array $candidate): void
    {
        $all = $this->installed();
        $all[$candidate['locale']] = $candidate;
        foreach ($all as $start => $m) {
            $seen = [];
            $code = $start;
            while ($code !== null) {
                if (isset($seen[$code])) {
                    throw new InvalidArgumentException('language_pack_fallback_cycle');
                }
                if (! isset($all[$code])) {
                    throw new InvalidArgumentException('language_pack_fallback_missing');
                }
                $seen[$code] = true;
                $code = $all[$code]['fallback'] ?? null;
            }
        }
    }

    /** @return array<string,mixed> */
    public function preview(string $raw): array
    {
        AuthenticationSettings::authorize();
        $p = $this->format->decode($raw);
        $allowed = array_keys($this->registry->sources());
        // A removed extension remains exportable without becoming an active
        // namespace. Imports may carry its exact old data, never create/change it.
        if (is_string($p['locale'] ?? null) && isset($this->installed()[$p['locale']])) {
            $previous = $this->pack($p['locale'], true);
            foreach (array_keys($previous['messages']) as $namespace) {
                if (! is_string($namespace)) {
                    throw new InvalidArgumentException('language_pack_namespace');
                }
                if (! in_array($namespace, $allowed, true) && isset($p['messages'][$namespace])) {
                    if ($p['messages'][$namespace] !== $previous['messages'][$namespace] || ($p['source_hashes'][$namespace] ?? null) !== ($previous['source_hashes'][$namespace] ?? null)) {
                        throw new InvalidArgumentException('language_pack_namespace');
                    }
                    $allowed[] = $namespace;
                }
            }
        }
        $report = $this->format->validate($p, $this->registry->sources(), $allowed);
        $this->graph($p);

        return ['pack' => $p, 'report' => $report];
    }

    /** @param array<string,mixed> $p */
    private function append(array $p, string $action, bool $reviewed = false, ?string $restored = null): string
    {
        $id = (string) Str::uuid();
        $raw = Scope::json($p);
        // All callers hold the installation preference row lock; timestamps may coincide.
        $number = 1 + (int) DB::table('language_pack_versions')->where('locale', $p['locale'])->max('number');
        DB::table('language_pack_versions')->insert(['id' => $id, 'locale' => $p['locale'], 'number' => $number, 'pack' => $raw, 'sha256' => hash('sha256', $raw), 'action' => $action, 'operator_reviewed' => $reviewed, 'restored_from' => $restored, 'created_by' => auth()->id(), 'created_at' => now()]);
        ManagementEvents::record('installation.language.'.$action.'.v1', null, ['locale' => $p['locale'], 'version' => $id, 'sha256' => hash('sha256', $raw), 'reviewed_by_operator' => $reviewed]);

        return $id;
    }

    private function changed(): void
    {
        $this->metadata = null;
        $this->default = null;
        $this->runtime = [];
    }

    /** Previously published data must remain editable after source/catalog upgrades.
     * Import/publication validation stays strict; stale variable sets are flagged here.
     *
     * @param array<string,mixed> $pack
     * @return array<string,mixed> */
    private function report(array $pack): array
    {
        $missing = $obsolete = $review = $issues = [];
        $translated = $total = 0;
        $sources = $this->registry->sources();
        foreach ($pack['messages'] as $ns => $values) {
            foreach ($values as $key => $value) {
                $id = $ns.'.'.$key;
                if (! isset($sources[$ns][$key])) {
                    $obsolete[] = $id;

                    continue;
                }
                if (($pack['source_hashes'][$ns][$key] ?? '') !== hash('sha256', $sources[$ns][$key])) {
                    $review[] = $id;
                }
                if (trim($value) !== '') {
                    try {
                        $this->format->message($value, $sources[$ns][$key]);
                    } catch (InvalidArgumentException $e) {
                        $review[] = $id;
                        $issues[$id] = $e->getMessage();
                    }
                }
            }
        }
        foreach ($sources as $ns => $values) {
            foreach ($values as $key => $value) {
                $total++;
                if (trim($pack['messages'][$ns][$key] ?? '') === '') {
                    $missing[] = $ns.'.'.$key;
                } else {
                    $translated++;
                }
            }
        }
        $review = array_values(array_unique($review));

        return compact('missing', 'obsolete', 'review', 'issues', 'translated', 'total');
    }

    /** @param array<string,mixed> $pack */
    public function save(array $pack, ?string $expected, string $action = 'draft', ?string $restored = null): string
    {
        AuthenticationSettings::authorize();

        return DB::transaction(function () use ($pack, $expected, $action, $restored) {
            DB::table('language_preferences')->where('id', 1)->lockForUpdate()->firstOrFail();
            $this->changed();
            if ($action !== 'restored_draft') {
                $this->preview(Scope::json($pack));
            }
            $row = DB::table('language_packs')->where('locale', $pack['locale'])->lockForUpdate()->first();
            abort_unless(($row->version ?? null) === $expected, 409, 'language_pack_stale');
            if (! $row) {
                abort_unless(DB::table('language_packs')->count() < 100, 422, 'language_pack_installation_limit');
                $base = $this->installed()[$pack['locale']] ?? $pack;
                DB::table('language_packs')->insert(['locale' => $pack['locale'], 'native_name' => $base['native_name'], 'direction' => $base['direction'], 'fallback' => $base['fallback'], 'enabled' => $base['enabled'] ?? false, 'version' => (string) Str::uuid(), 'updated_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
            }
            $id = $this->append($pack, $action, false, $restored);
            DB::table('language_packs')->where('locale', $pack['locale'])->update(['draft_id' => $id, 'version' => (string) Str::uuid(), 'updated_by' => auth()->id(), 'updated_at' => now()]);
            $this->changed();

            return $id;
        });
    }

    /** Imports augment the current draft. Empty template entries never erase custom wording.
     * Clearing a translation is an explicit editor action, not an import side effect. */
    public function importDraft(string $raw, ?string $expected): string
    {
        AuthenticationSettings::authorize();

        return DB::transaction(function () use ($raw, $expected) {
            DB::table('language_preferences')->where('id', 1)->lockForUpdate()->firstOrFail();
            $this->changed();
            $incoming = $this->preview($raw)['pack'];
            $locale = $incoming['locale'];
            $pack = isset($this->installed()[$locale]) ? $this->pack($locale, true) : $incoming;
            foreach (['native_name', 'direction', 'fallback'] as $field) {
                $pack[$field] = $incoming[$field];
            }
            foreach ($incoming['messages'] as $namespace => $messages) {
                foreach ($messages as $key => $value) {
                    if (trim($value) === '') {
                        continue;
                    }
                    $pack['messages'][$namespace][$key] = $value;
                    $pack['source_hashes'][$namespace][$key] = $incoming['source_hashes'][$namespace][$key] ?? '';
                }
            }

            return $this->save($pack, $expected, 'imported_draft');
        });
    }

    public function publish(string $locale, string $expected, bool $enable, bool $reviewed): void
    {
        AuthenticationSettings::authorize();
        abort_unless($reviewed, 422, 'language_pack_review_required');
        DB::transaction(function () use ($locale, $expected, $enable) {
            DB::table('language_preferences')->where('id', 1)->lockForUpdate()->firstOrFail();
            $this->changed();
            $row = DB::table('language_packs')->where('locale', $locale)->lockForUpdate()->firstOrFail();
            abort_unless($row->version === $expected, 409, 'language_pack_stale');
            abort_if(! $enable && ($locale === 'en' || $locale === $this->defaultLocale()), 422, 'language_pack_default_must_remain_enabled');
            $p = $this->pack($locale, true);
            $this->preview(Scope::json($p));
            foreach ($p['messages'] as $ns => $values) {
                foreach ($values as $key => $value) {
                    if (isset($this->registry->sources()[$ns][$key])) {
                        $p['source_hashes'][$ns][$key] = hash('sha256', $this->registry->sources()[$ns][$key]);
                    }
                }
            }
            $id = $this->append($p, 'published', true);
            DB::table('language_packs')->where('locale', $locale)->update(['native_name' => $p['native_name'], 'direction' => $p['direction'], 'fallback' => $p['fallback'], 'draft_id' => $id, 'published_id' => $id, 'enabled' => $enable, 'version' => (string) Str::uuid(), 'updated_by' => auth()->id(), 'updated_at' => now()]);
            $this->changed();
        });
    }

    public function restore(string $locale, string $version, string $expected): void
    {
        AuthenticationSettings::authorize();
        $this->save($this->version($locale, $version), $expected, 'restored_draft', $version);
    }

    public function setDefault(string $locale, string $expected): void
    {
        AuthenticationSettings::authorize();
        DB::transaction(function () use ($locale, $expected) {
            $r = DB::table('language_preferences')->where('id', 1)->lockForUpdate()->firstOrFail();
            $this->changed();
            abort_unless($r->version === $expected, 409, 'language_pack_stale');
            abort_unless($this->installed()[$locale]['enabled'] ?? false, 422, 'language_pack_disabled');
            DB::table('language_preferences')->where('id', 1)->update(['default_locale' => $locale, 'version' => (string) Str::uuid(), 'updated_by' => auth()->id(), 'updated_at' => now()]);
            ManagementEvents::record('installation.language.default.v1', null, ['locale' => $locale]);
            $this->changed();
        });
    }

    /** @return array<string,mixed> */
    public function export(string $locale, bool $missing = false): array
    {
        AuthenticationSettings::authorize();
        $p = $this->pack($locale, true);
        $original = $p;
        if ($missing) {
            $p['messages'] = $p['source_hashes'] = [];
        }
        foreach ($this->registry->sources() as $ns => $values) {
            foreach ($values as $key => $source) {
                if ($missing && trim($original['messages'][$ns][$key] ?? '') !== '') {
                    continue;
                }
                $p['messages'][$ns][$key] ??= '';
                $p['source_hashes'][$ns][$key] ??= hash('sha256', $source);
            }
        }

        return $p;
    }

    /** @return array<string,mixed> */
    public function manage(?string $locale, string $query = '', string $filter = 'all', int $page = 1, int $historyPage = 1): array
    {
        AuthenticationSettings::authorize();
        $installed = [];
        foreach ($this->installed() as $code => $meta) {
            $p = $this->pack($code, true);
            $installed[] = [...$meta, 'report' => $this->summary($this->report($p))];
        }
        $locale ??= $this->defaultLocale();
        $pack = $this->pack($locale, true);
        $report = $this->report($pack);
        $missing = array_fill_keys($report['missing'], true);
        $obsolete = array_fill_keys($report['obsolete'], true);
        $review = array_fill_keys($report['review'], true);
        $rows = [];
        $all = $this->registry->sources();
        foreach ($pack['messages'] as $ns => $messages) {
            $all[$ns] = [...$messages, ...($all[$ns] ?? [])];
        }
        foreach ($all as $ns => $messages) {
            foreach ($messages as $key => $source) {
                $id = $ns.'.'.$key;
                $state = isset($obsolete[$id]) ? 'obsolete' : (isset($missing[$id]) ? 'missing' : (isset($review[$id]) ? 'review' : 'provided'));
                $value = $pack['messages'][$ns][$key] ?? '';
                if (($filter === 'all' || $filter === $state) && ($query === '' || mb_stripos($id.' '.$source.' '.$value, $query) !== false)) {
                    $rows[] = ['namespace' => $ns, 'key' => $key, 'source' => $state === 'obsolete' ? null : $source, 'value' => $value, 'state' => $state, 'issue' => $report['issues'][$id] ?? null];
                }
            }
        }
        $preference = DB::table('language_preferences')->where('id', 1)->firstOrFail();
        $history = DB::table('language_pack_versions')->where('locale', $locale);
        $historyPages = max(1, (int) ceil((clone $history)->count() / 20));
        $historyPage = min($historyPage, $historyPages);
        $versions = $history->orderByDesc('number')->offset(($historyPage - 1) * 20)->limit(20)->get(['id', 'number', 'action', 'created_by', 'created_at', 'operator_reviewed', 'restored_from']);

        return ['installed' => $installed, 'locale' => $locale, 'metadata' => array_intersect_key($pack, array_flip(['schema_version', 'catalog_version', 'locale', 'native_name', 'direction', 'fallback'])), 'lock_version' => $this->installed()[$locale]['version'] ?? null, 'rows' => array_slice($rows, ($page - 1) * 50, 50), 'total' => count($rows), 'page' => $page, 'pages' => max(1, (int) ceil(count($rows) / 50)), 'query' => $query, 'filter' => $filter, 'report' => $this->summary($report), 'versions' => $versions, 'history_page' => $historyPage, 'history_pages' => $historyPages, 'default_locale' => $preference->default_locale, 'default_version' => $preference->version];
    }

    /** @param array<string,mixed> $report
     * @return array<string,int> */
    private function summary(array $report): array
    {
        return ['provided' => $report['translated'], 'total' => $report['total'], 'missing' => count($report['missing']), 'obsolete' => count($report['obsolete']), 'review' => count($report['review']), 'invalid' => count($report['issues'] ?? [])];
    }

    /** @param list<array{namespace:string,key:string,value:string}> $changes */
    public function edit(string $locale, ?string $expected, array $changes): void
    {
        AuthenticationSettings::authorize();
        $pack = $this->pack($locale, true);
        foreach ($changes as $change) {
            $source = $this->registry->sources()[$change['namespace']][$change['key']] ?? null;
            abort_unless($source !== null, 422, 'language_pack_unknown_key');
            $pack['messages'][$change['namespace']][$change['key']] = $change['value'];
            $pack['source_hashes'][$change['namespace']][$change['key']] = hash('sha256', $source);
        }
        $this->save($pack, $expected);
    }
}
