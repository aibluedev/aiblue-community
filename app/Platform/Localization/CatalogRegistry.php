<?php

namespace App\Platform\Localization;

use App\Contracts\LanguageCatalogs;
use InvalidArgumentException;
use RuntimeException;

/** Public source catalogs contain application labels only, never tenant-authored content. */
final class CatalogRegistry implements LanguageCatalogs
{
    /** @var array<string,array<string,string>> */
    private array $sources = [];

    /** @var array<string,array<string,string>> */
    private array $aliases = [];

    /** @var array<string,string> */
    private array $extensionDigests = [];

    private ?string $sourceDigest = null;

    public function revision(): string
    {
        if ($this->sourceDigest === null) {
            $digest = hash_file('sha256', lang_path('catalogs/community.source.json'));
            if ($digest === false) {
                throw new RuntimeException('language_source_unavailable');
            }
            $this->sourceDigest = $digest;
        }

        return hash('sha256', $this->sourceDigest.json_encode($this->extensionDigests, JSON_THROW_ON_ERROR));
    }

    private function loadCommunity(): void
    {
        if (isset($this->sources['community'])) {
            return;
        }
        $source = app(PackFormat::class)->decodeShippedSource((string) file_get_contents(lang_path('catalogs/community.source.json')));
        $this->store('community', $source['messages'], $source['aliases']);
    }

    /** @param array<array-key,mixed> $messages
     * @param array<array-key,mixed> $aliases */
    public function register(string $namespace, array $messages, array $aliases = []): void
    {
        if ($namespace === 'community') {
            throw new InvalidArgumentException('language_namespace_invalid_or_registered');
        }
        $this->store($namespace, $messages, $aliases);
        $this->extensionDigests[$namespace] = hash('sha256', json_encode([$messages, $aliases], JSON_THROW_ON_ERROR));
    }

    /** @param array<array-key,mixed> $messages
     * @param array<array-key,mixed> $aliases */
    private function store(string $namespace, array $messages, array $aliases): void
    {
        if (! preg_match('/\A[a-z][a-z0-9_-]{0,59}\z/', $namespace) || isset($this->sources[$namespace]) || count($messages) > 5000) {
            throw new InvalidArgumentException('language_namespace_invalid_or_registered');
        }
        foreach ($messages as $key => $value) {
            if (! is_string($key) || ! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,159}\z/', $key) || ! is_string($value) || mb_strlen($value) > 12000) {
                throw new InvalidArgumentException('language_source_invalid');
            }
            app(PackFormat::class)->message($value, $value);
        }
        foreach ($aliases as $alias => $key) {
            if (! is_string($alias) || strlen($alias) > 24000 || ! is_string($key) || ! isset($messages[$key])) {
                throw new InvalidArgumentException('language_alias_invalid');
            }
        }
        $this->sources[$namespace] = $messages;
        $this->aliases[$namespace] = $aliases;
    }

    public function sources(): array
    {
        $this->loadCommunity();

        return ['community' => $this->sources['community']] + $this->sources;
    }

    /** @return array<string,array<string,string>> */
    public function aliases(): array
    {
        $this->loadCommunity();

        return ['community' => $this->aliases['community']] + $this->aliases;
    }

    /** @return array<string,array<string,mixed>> */
    public function shipped(): array
    {
        return app(PackFormat::class)->decode((string) file_get_contents(lang_path('catalogs/packs.json')));
    }

    /** No database needed: used by setup and as the immutable base below overrides.
     * @return array<string,mixed>|null */
    public function base(string $locale): ?array
    {
        $m = $this->shipped()[$locale] ?? null;
        if (! $m) {
            return null;
        }
        if (! PackFormat::locale($locale)) {
            throw new InvalidArgumentException('language_locale_invalid');
        }
        $raw = (string) file_get_contents(lang_path('packs/'.$locale.'.json'));
        if (! hash_equals($m['sha256'], hash('sha256', $raw))) {
            throw new InvalidArgumentException('language_base_integrity');
        }
        $p = app(PackFormat::class)->decode($raw);
        if ($p['locale'] !== $locale) {
            throw new InvalidArgumentException('language_base_integrity');
        }
        app(PackFormat::class)->validate($p, $this->sources(), array_keys($this->sources()));

        return $p;
    }
}
