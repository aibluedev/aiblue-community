<?php

namespace App\Platform\Privacy;

use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Identity\ManagementEvents;
use App\Platform\Localization\LanguagePacks;
use App\Platform\Localization\PackFormat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Installation-global authored legal content. Public readers resolve only published revisions. */
final class LegalDocuments
{
    public const KINDS = ['privacy', 'terms', 'cookies', 'contact'];

    /** @return array<string,mixed>|null */
    public function published(string $kind, string $locale, ?string $revision = null): ?array
    {
        abort_unless(in_array($kind, self::KINDS, true), 404);
        if (! app(PrivacyPreferences::class)->settings()) {
            return null;
        }
        $packs = app(LanguagePacks::class);
        $locales = array_values(array_unique([preg_match('/\A'.PackFormat::LOCALE_PATTERN.'\z/', $locale) ? $locale : $packs->resolve(null), $packs->resolve(null), 'en']));
        foreach ($locales as $candidate) {
            $query = DB::table('legal_document_versions as v')->join('legal_documents as d', 'd.id', '=', 'v.document_id')->where('d.kind', $kind)->where('d.locale', $candidate)->where('v.action', 'published')->where('v.effective_at', '<=', now());
            if ($revision !== null) {
                $query->where('v.id', $revision);
            }
            $v = $query->select('v.*', 'd.kind', 'd.locale')->orderByDesc('v.number')->first();
            if ($v) {
                $sourceLocale = $v->source_revision ? DB::table('legal_document_versions as v')->join('legal_documents as d', 'd.id', '=', 'v.document_id')->where('v.id', $v->source_revision)->value('d.locale') : null;
                $source = $v->source_revision ? DB::table('legal_document_versions as v')->join('legal_documents as d', 'd.id', '=', 'v.document_id')->where('d.kind', $kind)->where('d.locale', $sourceLocale)->where('v.action', 'published')->where('v.effective_at', '<=', now())->orderByDesc('v.number')->value('v.id') : null;

                return [...array_diff_key((array) $v, ['author_id' => true, 'publisher_id' => true]), 'effective_at' => CarbonImmutable::parse($v->effective_at)->toIso8601String(), 'requested_locale' => $locale, 'fallback' => $candidate !== $locale, 'source_changed' => $v->source_revision !== null && $v->source_revision !== $source, 'url' => '/legal/'.$kind.'?'.http_build_query(['document_locale' => $candidate, 'revision' => $v->id])];
            }
        }

        return null;
    }

    /** @return list<array<string,string>> */
    public function links(string $locale): array
    {
        $links = [];
        foreach (self::KINDS as $kind) {
            $r = $this->published($kind, $locale);
            if ($r) {
                $links[] = ['kind' => $kind, 'title' => $r['title'], 'locale' => $r['locale'], 'url' => $r['url']];
            }
        }

        return $links;
    }

    /** @return array<string,mixed> */
    public function manage(string $kind, string $locale, int $page = 1): array
    {
        AuthenticationSettings::authorize();
        abort_unless(in_array($kind, self::KINDS, true) && in_array($locale, array_column(app(LanguagePacks::class)->enabled(), 'locale'), true), 422);
        $d = DB::table('legal_documents')->where('kind', $kind)->where('locale', $locale)->first();
        $history = $d ? DB::table('legal_document_versions')->where('document_id', $d->id)->orderByDesc('number')->paginate(20, ['id', 'number', 'action', 'title', 'change_summary', 'author_id', 'publisher_id', 'created_at'], 'page', $page)->toArray() : ['data' => [], 'current_page' => 1, 'last_page' => 1];

        return ['kind' => $kind, 'locale' => $locale, 'version' => $d?->version, 'draft' => $d?->draft_id ? (array) DB::table('legal_document_versions')->where('id', $d->draft_id)->first() : null, 'published' => $this->published($kind, $locale), 'history' => $history, 'sources' => $this->sourceChoices($kind), 'kinds' => self::KINDS];
    }

    /** @return list<array<string,mixed>> */
    private function sourceChoices(string $kind): array
    {
        return array_values(DB::table('legal_document_versions as v')->join('legal_documents as d', 'd.id', '=', 'v.document_id')->where('d.kind', $kind)->where('v.action', 'published')->orderByDesc('v.created_at')->limit(100)->get(['v.id', 'v.title', 'v.number', 'd.locale'])->map(fn ($r) => (array) $r)->all());
    }

    /** @param array<string,mixed> $data */
    public function save(string $kind, string $locale, array $data): string
    {
        AuthenticationSettings::authorize();
        $this->manage($kind, $locale);
        $d = Validator::make($data, ['version' => ['present', 'nullable', 'uuid'], 'title' => ['required', 'string', 'max:160', 'not_regex:/[<>\x00-\x1f]/'], 'content' => ['required', 'string', 'max:200000'], 'change_summary' => ['required', 'string', 'max:1000'], 'effective_at' => ['required', 'date'], 'source_revision' => ['present', 'nullable', 'uuid']])->validate();
        // Markdown is rendered through the same allowlisted renderer as chat/Canvas.
        // Refuse active HTML at input too; raw scripts and executable templates are not a legal editor feature.
        abort_if(strlen($d['content']) > 400000 || preg_match('/<\s*\/?\s*[a-z!]|\x00/iu', $d['content']) || ! mb_check_encoding($d['content'], 'UTF-8'), 422, 'legal_content_unsafe');

        return DB::transaction(function () use ($kind, $locale, $d) {
            DB::table('privacy_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            $row = DB::table('legal_documents')->where('kind', $kind)->where('locale', $locale)->lockForUpdate()->first();
            abort_unless(($row?->version) === $d['version'], 409, 'legal_document_changed');
            if ($d['source_revision']) {
                $source = DB::table('legal_document_versions as v')->join('legal_documents as d', 'd.id', '=', 'v.document_id')->where('v.id', $d['source_revision'])->where('d.kind', $kind)->where('d.locale', '<>', $locale)->where('v.action', 'published')->exists();
                abort_unless($source, 422, 'legal_translation_source_invalid');
            }
            if (! $row) {
                $id = (string) Str::uuid();
                DB::table('legal_documents')->insert(['id' => $id, 'kind' => $kind, 'locale' => $locale, 'version' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
                $row = DB::table('legal_documents')->where('id', $id)->firstOrFail();
            }

            return $this->revision($row, $d, 'draft');
        });
    }

    /** @param array<string,mixed> $data */
    private function revision(\stdClass $row, array $data, string $action, ?string $restored = null): string
    {
        $id = (string) Str::uuid();
        $payload = array_intersect_key($data, array_flip(['title', 'content', 'change_summary', 'effective_at', 'source_revision']));
        DB::table('legal_document_versions')->insert([...$payload, 'id' => $id, 'document_id' => $row->id, 'number' => 1 + (int) DB::table('legal_document_versions')->where('document_id', $row->id)->max('number'), 'action' => $action, 'sha256' => hash('sha256', $payload['content']), 'restored_from' => $restored, 'author_id' => $data['author_id'] ?? auth()->id(), 'publisher_id' => $action === 'published' ? auth()->id() : null, 'published_at' => $action === 'published' ? now() : null, 'created_at' => now()]);
        DB::table('legal_documents')->where('id', $row->id)->update(['version' => $id, 'draft_id' => $action === 'draft' ? $id : null, 'updated_at' => now()]);
        ManagementEvents::record('legal.document.'.$action.'.v1', null, ['document_id' => $row->id, 'revision_id' => $id, 'kind' => $row->kind, 'locale' => $row->locale, 'content_sha256' => hash('sha256', $payload['content'])]);

        return $id;
    }

    public function publish(string $kind, string $locale, string $version): string
    {
        AuthenticationSettings::authorize();

        return DB::transaction(function () use ($kind, $locale, $version) {
            DB::table('privacy_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            $row = DB::table('legal_documents')->where('kind', $kind)->where('locale', $locale)->lockForUpdate()->firstOrFail();
            abort_unless($row->version === $version && $row->draft_id === $version, 409, 'legal_document_changed');
            $draft = DB::table('legal_document_versions')->where('id', $version)->firstOrFail();

            return $this->revision($row, (array) $draft, 'published');
        });
    }

    public function restore(string $kind, string $locale, string $version, string $revision): string
    {
        AuthenticationSettings::authorize();

        return DB::transaction(function () use ($kind, $locale, $version, $revision) {
            DB::table('privacy_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            $row = DB::table('legal_documents')->where('kind', $kind)->where('locale', $locale)->lockForUpdate()->firstOrFail();
            abort_unless($row->version === $version, 409, 'legal_document_changed');
            $old = DB::table('legal_document_versions')->where('document_id', $row->id)->where('id', $revision)->firstOrFail();

            return $this->revision($row, (array) $old, 'draft', $revision);
        });
    }
}
