<?php

namespace App\Platform\Privacy;

use App\Contracts\TrackingConsent;
use App\Platform\AI\Scope;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Identity\ManagementEvents;
use App\Platform\Localization\LanguagePacks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class PrivacyPreferences implements TrackingConsent
{
    public const COOKIE = 'aiblue_privacy';

    private bool $loaded = false;

    private ?\stdClass $configuration = null;

    public function __construct(private TrackingInventory $inventory) {}

    public function register(string $purpose, string $provider, string $description, array $identifiers, string $duration): void
    {
        $this->inventory->register($purpose, $provider, $description, $identifiers, $duration);
    }

    public function settings(): ?\stdClass
    {
        if (! $this->loaded) {
            $this->configuration = Schema::hasTable('privacy_settings') ? DB::table('privacy_settings')->where('id', 1)->first() : null;
            $this->loaded = true;
        }

        return $this->configuration;
    }

    /** @return list<string>|null */
    private function selected(): ?array
    {
        $r = $this->settings();
        if (! $r || ! Str::isUuid($r->version) || $r->retention_days < 1 || $r->retention_days > 730 || preg_match('/\A[a-f0-9]{64}\z/', $r->inventory_sha256) !== 1) {
            return null;
        }
        try {
            $values = json_decode($r->purposes, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (! is_array($values) || ! array_is_list($values) || count($values) > 30) {
            return null;
        }
        $out = [];
        foreach ($values as $v) {
            if (! is_string($v) || preg_match('/\A[a-z][a-z0-9_.-]{2,59}\z/', $v) !== 1 || in_array($v, $out, true)) {
                return null;
            } $out[] = $v;
        }

        return $out;
    }

    /** @return array<string,array<string,mixed>> */
    public function enabled(): array
    {
        return array_intersect_key($this->inventory->optional(), array_flip($this->selected() ?? []));
    }

    private function visitor(Request $r): ?string
    {
        $id = $r->cookie(self::COOKIE);

        return is_string($id) && preg_match('/\A[A-Za-z0-9]{64}\z/', $id) ? $id : null;
    }

    private function latest(Request $r): ?\stdClass
    {
        $id = $this->visitor($r);

        return $id && $this->settings() ? DB::table('privacy_choices')->where('visitor_hash', hash('sha256', $id))->where('expires_at', '>', now())->orderByDesc('sequence')->first() : null;
    }

    /** @return array<string,bool> */
    private function values(?\stdClass $choice): array
    {
        if (! $choice) {
            return [];
        }
        try {
            $values = json_decode($choice->choices, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (! is_array($values) || count($values) > 30) {
            return [];
        }
        $out = [];
        foreach ($values as $key => $value) {
            if (! is_string($key) || ! is_bool($value)) {
                return [];
            } $out[$key] = $value;
        }

        return $out;
    }

    public function allows(Request $request, string $purpose): bool
    {
        $r = $this->settings();
        $last = $this->latest($request);

        return $this->selected() !== null && $r && hash_equals($r->inventory_sha256, hash('sha256', Scope::json($this->enabled()))) && isset($this->enabled()[$purpose]) && $last && $last->configuration_version === $r->version && ($this->values($last)[$purpose] ?? false) === true;
    }

    /** @return array<string,mixed> */
    public function projection(Request $request): array
    {
        $r = $this->settings();
        $last = $this->latest($request);
        $purposes = $this->enabled();
        $choices = [];
        foreach ($purposes as $key => $p) {
            $choices[$key] = $this->selected() !== null && $last && $r && hash_equals($r->inventory_sha256, hash('sha256', Scope::json($purposes))) && $last->configuration_version === $r->version && ($this->values($last)[$key] ?? false) === true;
        }

        return ['version' => $this->selected() !== null ? $r?->version : null, 'inventory_review_required' => $r && ($this->selected() === null || ! hash_equals($r->inventory_sha256, hash('sha256', Scope::json($purposes)))), 'banner_enabled' => $this->selected() !== null && (bool) ($r->banner_enabled ?? false), 'choice_current' => $this->selected() !== null && $last && $r && hash_equals($r->inventory_sha256, hash('sha256', Scope::json($purposes))) && $last->configuration_version === $r->version, 'choices' => $choices, 'purposes' => $purposes, 'inventory' => $this->inventory->necessary(), 'retention_days' => $r?->retention_days, 'last_choice_at' => $last?->created_at];
    }

    /** @param array<string,mixed> $data
     * @return array{visitor:string,days:int} */
    public function choose(Request $r, array $data): array
    {
        $d = Validator::make($data, ['version' => ['required', 'uuid'], 'choices' => ['present', 'array', 'max:30'], 'choices.*' => ['required', 'boolean'], 'action' => ['required', Rule::in(['accept', 'reject', 'custom', 'withdraw'])]])->validate();
        abort_if(! in_array($d['action'], ['withdraw', 'reject'], true) && array_diff(array_keys($d['choices']), array_keys($this->enabled())) !== [], 422, 'privacy_purpose_unknown');

        return DB::transaction(function () use ($r, $d) {
            $settings = DB::table('privacy_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            abort_unless(hash_equals($settings->version, $d['version']), 409, 'privacy_configuration_changed');
            $this->configuration = $settings;
            $this->loaded = true;
            abort_unless($this->selected() !== null, 503, 'privacy_configuration_unavailable');
            abort_unless(in_array($d['action'], ['withdraw', 'reject'], true) || hash_equals($settings->inventory_sha256, hash('sha256', Scope::json($this->enabled()))), 409, 'privacy_inventory_review_required');
            $visitor = $this->visitor($r) ?? Str::random(64);
            $previous = $this->latest($r);
            $choices = [];
            foreach ($this->enabled() as $purpose => $definition) {
                $choices[$purpose] = in_array($d['action'], ['withdraw', 'reject'], true) ? false : ($d['action'] === 'accept' || ($d['choices'][$purpose] ?? false) === true);
            }
            DB::table('privacy_choices')->insert(['id' => (string) Str::uuid(), 'visitor_hash' => hash('sha256', $visitor), 'configuration_version' => $settings->version, 'choices' => Scope::json($choices), 'locale' => app()->getLocale(), 'action' => $d['action'], 'previous_id' => $previous?->id, 'expires_at' => now()->addDays($settings->retention_days), 'created_at' => now()]);

            return ['visitor' => $visitor, 'days' => $settings->retention_days];
        });
    }

    /** @return array<string,mixed> */
    public function manage(): array
    {
        AuthenticationSettings::authorize();

        return ['configuration' => [...(array) $this->settings(), 'purposes' => Scope::json($this->selected() ?? [])], 'available' => $this->inventory->optional(), 'necessary' => $this->inventory->necessary(), 'inventory_review_required' => ! hash_equals($this->settings()->inventory_sha256, hash('sha256', Scope::json($this->enabled())))];
    }

    /** @param array<string,mixed> $data */
    public function configure(array $data): void
    {
        AuthenticationSettings::authorize();
        $d = Validator::make($data, ['version' => ['required', 'uuid'], 'banner_enabled' => ['required', 'boolean'], 'purposes' => ['present', 'array', 'max:30'], 'purposes.*' => ['required', 'distinct', Rule::in(array_keys($this->inventory->optional()))], 'require_terms' => ['required', 'boolean'], 'reaccept_existing' => ['required', 'boolean'], 'retention_days' => ['required', 'integer', 'between:1,730']])->validate();
        if ($d['require_terms']) {
            abort_unless(app(LegalDocuments::class)->published('terms', app(LanguagePacks::class)->resolve(null)) !== null, 422, 'publish_terms_before_requiring_acceptance');
        }
        DB::transaction(function () use ($d) {
            $old = DB::table('privacy_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            abort_unless(hash_equals($old->version, $d['version']), 409, 'privacy_configuration_changed');
            $version = (string) Str::uuid();
            $config = [...array_diff_key($d, ['version' => true]), 'inventory_sha256' => hash('sha256', Scope::json(array_intersect_key($this->inventory->optional(), array_flip($d['purposes']))))];
            DB::table('privacy_settings')->where('id', 1)->update([...$config, 'purposes' => Scope::json($d['purposes']), 'version' => $version, 'terms_required_since' => $d['require_terms'] ? ($old->terms_required_since ?? now()) : null, 'terms_required_after_user_id' => $d['require_terms'] ? ($old->terms_required_after_user_id ?? (int) DB::table('users')->max('id')) : null, 'updated_by' => auth()->id(), 'updated_at' => now()]);
            DB::table('privacy_config_versions')->insert(['id' => $version, 'configuration' => Scope::json($config), 'created_by' => auth()->id(), 'created_at' => now()]);
            ManagementEvents::record('privacy.configuration.changed.v1', null, ['version' => $version, 'previous_version' => $old->version]);
            $this->loaded = false;
            $this->configuration = null;
        });
    }
}
