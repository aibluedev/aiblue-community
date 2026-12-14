<?php

namespace App\Platform\Localization;

use InvalidArgumentException;
use JsonException;

/** JSON is data only. Duplicate detection uses decoded keys, including escaped aliases. */
final class PackFormat
{
    public const MAX_BYTES = 2097152;

    public const MAX_TOKENS = 40000;

    // Built-in source contains aliases as well as labels; never use this budget for imports.
    public const MAX_SHIPPED_SOURCE_TOKENS = 80000;

    public const LOCALE_PATTERN = '[a-z]{2,3}(?:_[A-Z][a-z]{3})?(?:_(?:[A-Z]{2}|[0-9]{3}))?';

    public static function locale(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A'.self::LOCALE_PATTERN.'\z/', $value) === 1;
    }

    /** @return array<string,mixed> */
    public function decode(string $raw): array
    {
        return $this->decodeBounded($raw, self::MAX_TOKENS);
    }

    /** Only the fixed shipped community.source.json loader and its qualification use this entry.
     * External/imported packs always use decode; no caller-supplied resource limit is exposed.
     *
     * @return array<string,mixed> */
    public function decodeShippedSource(string $raw): array
    {
        $source = $this->decodeBounded($raw, self::MAX_SHIPPED_SOURCE_TOKENS);
        $keys = ['schema_version', 'catalog_version', 'namespace', 'messages', 'aliases'];
        if (array_diff(array_keys($source), $keys) !== [] || array_diff($keys, array_keys($source)) !== []
            || $source['schema_version'] !== 1 || $source['catalog_version'] !== 1 || $source['namespace'] !== 'community'
            || ! is_array($source['messages']) || ! is_array($source['aliases'])) {
            throw new InvalidArgumentException('language_source_schema');
        }

        return $source;
    }

    /** Same byte, encoding, depth, syntax and decoded-key dedup bounds for both trusted source and imports.
     * @return array<string,mixed> */
    private function decodeBounded(string $raw, int $maximumTokens): array
    {
        if (strlen($raw) > self::MAX_BYTES || ! mb_check_encoding($raw, 'UTF-8')) {
            throw new InvalidArgumentException('language_pack_size_or_encoding');
        }
        // Bound structural work before allocating an arbitrarily large decoded array.
        // A key token is decoded independently so escaped aliases cannot bypass dedup.
        $stack = [];
        $cursor = $tokens = 0;
        while (preg_match('/"(?:[^"\\\\]|\\\\.)*"|[{}\[\]:,]/s', $raw, $match, PREG_OFFSET_CAPTURE, $cursor)) {
            [$token, $offset] = $match[0];
            $cursor = $offset + strlen($token);
            if (++$tokens > $maximumTokens || count($stack) > 16) {
                throw new InvalidArgumentException('language_pack_structure_limit');
            }
            if ($token === '{' || $token === '[') {
                $stack[] = ['object' => $token === '{', 'keys' => []];
            } elseif ($token === '}' || $token === ']') {
                array_pop($stack);
            } elseif (str_starts_with($token, '"') && preg_match('/\G\s*:/', $raw, $unused, 0, $cursor)) {
                $top = count($stack) - 1;
                if ($top < 0 || ! $stack[$top]['object']) {
                    throw new InvalidArgumentException('language_pack_invalid_json');
                }
                try {
                    $key = json_decode($token, true, 2, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new InvalidArgumentException('language_pack_invalid_json');
                }
                if (array_key_exists($key, $stack[$top]['keys'])) {
                    throw new InvalidArgumentException('language_pack_duplicate_key');
                }
                $stack[$top]['keys'][$key] = true;
            }
        }
        if (preg_last_error() !== PREG_NO_ERROR) {
            throw new InvalidArgumentException('language_pack_structure_limit');
        }
        if (! str_starts_with(ltrim($raw), '{')) {
            throw new InvalidArgumentException('language_pack_object_required');
        }

        try {
            return json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('language_pack_invalid_json');
        }
    }

    /** @param array<string,mixed> $pack
     * @param array<string,array<string,string>> $source
     * @param list<string> $namespaces
     * @return array{missing:list<string>,obsolete:list<string>,review:list<string>,translated:int,total:int} */
    public function validate(array $pack, array $source, array $namespaces = ['community']): array
    {
        $required = ['schema_version', 'catalog_version', 'locale', 'native_name', 'direction', 'fallback', 'messages', 'source_hashes'];
        if (array_diff(array_keys($pack), $required) !== [] || array_diff($required, array_keys($pack)) !== [] || $pack['schema_version'] !== 1 || $pack['catalog_version'] !== 1) {
            throw new InvalidArgumentException('language_pack_schema');
        }
        $validLocale = self::locale(...);
        if (! $validLocale($pack['locale']) || ! is_string($pack['native_name']) || trim($pack['native_name']) === '' || mb_strlen($pack['native_name']) > 80 || preg_match('/[<>\x00-\x1f\x7f]/u', $pack['native_name']) || ! in_array($pack['direction'], ['ltr', 'rtl'], true) || ($pack['fallback'] !== null && ! $validLocale($pack['fallback']))) {
            throw new InvalidArgumentException('language_pack_metadata');
        }
        if ($pack['fallback'] === $pack['locale']) {
            throw new InvalidArgumentException('language_pack_fallback_cycle');
        }
        if (! is_array($pack['messages']) || ! is_array($pack['source_hashes']) || array_diff(array_keys($pack['messages']), $namespaces) !== [] || array_diff(array_keys($pack['source_hashes']), $namespaces) !== []) {
            throw new InvalidArgumentException('language_pack_namespace');
        }
        $missing = $obsolete = $review = [];
        $translated = $total = 0;
        foreach ($pack['messages'] as $namespace => $messages) {
            if (! is_array($messages) || ! is_array($pack['source_hashes'][$namespace] ?? null)) {
                throw new InvalidArgumentException('language_pack_values');
            }
            foreach ($messages as $key => $value) {
                if (! is_string($key) || ! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,159}\z/', $key) || ! is_string($value) || mb_strlen($value) > 12000 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', $value)) {
                    throw new InvalidArgumentException('language_pack_values');
                }
                $hash = $pack['source_hashes'][$namespace][$key] ?? null;
                if (! is_string($hash) || ! preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
                    throw new InvalidArgumentException('language_pack_source_hash');
                }
                $original = $source[$namespace][$key] ?? null;
                if ($original === null) {
                    $obsolete[] = $namespace.'.'.$key;

                    continue;
                }
                if (trim($value) !== '') {
                    $this->message($value, $original);
                }
                if (! hash_equals(hash('sha256', $original), $hash)) {
                    $review[] = $namespace.'.'.$key;
                }
            }
            if (array_diff(array_keys($pack['source_hashes'][$namespace]), array_keys($messages)) !== []) {
                throw new InvalidArgumentException('language_pack_orphan_hash');
            }
        }
        foreach ($source as $namespace => $messages) {
            foreach ($messages as $key => $original) {
                $total++;
                if (trim($pack['messages'][$namespace][$key] ?? '') === '') {
                    $missing[] = $namespace.'.'.$key;
                } else {
                    $translated++;
                }
            }
        }

        return compact('missing', 'obsolete', 'review', 'translated', 'total');
    }

    public function message(string $value, string $source): void
    {
        if (preg_match('/<\/?[a-zA-Z][^>]*>/u', $value) || preg_match('/\]\(\s*(?:javascript|data|vbscript):/i', $value)) {
            throw new InvalidArgumentException('language_pack_active_markup');
        }
        // Existing Laravel :name and frontend {name} placeholders. ICU execution is
        // deliberately not introduced by a data import. Laravel choice syntax stays data.
        $variables = function ($text) {
            preg_match_all('/(?<![\p{L}\p{N}_]):[a-zA-Z][a-zA-Z0-9_]*|\{[a-zA-Z][a-zA-Z0-9_]*\}/u', $text, $matches);
            $found = $matches[0];
            sort($found);

            return $found;
        };
        if ($variables($value) !== $variables($source)) {
            throw new InvalidArgumentException('language_pack_placeholders');
        }
        if (preg_match('/\{[^{}]*,\s*(?:plural|select|selectordinal)\b/', $value)) {
            throw new InvalidArgumentException('language_pack_unsupported_expression');
        }
        if (str_contains($source, '|')) {
            $parts = explode('|', $value);
            if (count($parts) !== count(explode('|', $source))) {
                throw new InvalidArgumentException('language_pack_plural');
            }
            foreach ($parts as $part) {
                if (trim($part) === '' || (preg_match('/\A\s*[\[{]/', $part) && ! preg_match('/\A\s*(?:\{-?\d+(?:,-?\d+)*\}|[\[\]](?:-?\d+|\*),(?:-?\d+|\*)[\[\]])\s*.+/us', $part))) {
                    throw new InvalidArgumentException('language_pack_plural');
                }
            }
        }
    }
}
