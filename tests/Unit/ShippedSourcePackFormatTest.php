<?php

namespace Tests\Unit;

use App\Platform\Localization\CatalogRegistry;
use App\Platform\Localization\PackFormat;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** Real parser and fixed-path registry; no application kernel, DB, imported executable or web upload. */
class ShippedSourcePackFormatTest extends TestCase
{
    private function source(int $messages = 4000, int $aliases = 6200): string
    {
        $text = $names = [];
        for ($i = 0; $i < $messages; $i++) {
            $text['message.'.$i] = 'Original public label '.$i;
        }
        for ($i = 0; $i < $aliases; $i++) {
            $names['Public label alias '.$i] = 'message.'.($i % $messages);
        }

        return json_encode(['schema_version' => 1, 'catalog_version' => 1, 'namespace' => 'community', 'messages' => $text, 'aliases' => $names], JSON_THROW_ON_ERROR);
    }

    private function reject(callable $operation, string $code): void
    {
        try {
            $operation();
            $this->fail('Bounded parser accepted invalid source/import');
        } catch (InvalidArgumentException $failure) {
            $this->assertSame($code, $failure->getMessage());
        }
    }

    public function test_source_above_web_token_limit_uses_dedicated_budget_while_standard_import_stays_bounded(): void
    {
        $format = new PackFormat;
        $raw = $this->source();
        $this->assertLessThan(PackFormat::MAX_BYTES, strlen($raw));
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|[{}\[\]:,]/s', $raw, $tokens);
        $this->assertGreaterThan(PackFormat::MAX_TOKENS, count($tokens[0]));
        $this->assertLessThan(PackFormat::MAX_SHIPPED_SOURCE_TOKENS, count($tokens[0]));
        $this->reject(fn () => $format->decode($raw), 'language_pack_structure_limit');
        $decoded = $format->decodeShippedSource($raw);
        $this->assertCount(4000, $decoded['messages']);
        $this->assertCount(6200, $decoded['aliases']);
        $this->assertSame('message.0', $decoded['aliases']['Public label alias 0']);
        $this->assertSame(40000, PackFormat::MAX_TOKENS);
        $this->assertSame(2097152, PackFormat::MAX_BYTES);
        $this->assertSame(80000, PackFormat::MAX_SHIPPED_SOURCE_TOKENS);
    }

    public function test_shipped_source_still_rejects_excess_structural_work_under_byte_limit(): void
    {
        $raw = $this->source(1, 20000);
        $this->assertLessThan(PackFormat::MAX_BYTES, strlen($raw));
        $this->reject(fn () => (new PackFormat)->decodeShippedSource($raw), 'language_pack_structure_limit');
    }

    public function test_dedicated_entry_is_only_source_schema_not_an_alternate_import_decoder(): void
    {
        $format = new PackFormat;
        $source = json_decode($this->source(1, 1), true, 16, JSON_THROW_ON_ERROR);
        foreach ([['namespace', 'arbitrary-extension'], ['schema_version', 2], ['catalog_version', 2], ['messages', 'bad'], ['aliases', null], ['locale', 'es']] as [$key, $value]) {
            $bad = [...$source, $key => $value];
            $this->reject(fn () => $format->decodeShippedSource(json_encode($bad, JSON_THROW_ON_ERROR)), 'language_source_schema');
        }
        $pack = ['schema_version' => 1, 'catalog_version' => 1, 'locale' => 'en', 'messages' => []];
        $this->reject(fn () => $format->decodeShippedSource(json_encode($pack, JSON_THROW_ON_ERROR)), 'language_source_schema');
    }

    public function test_shared_parser_keeps_size_encoding_depth_duplicates_and_malformed_json_guards(): void
    {
        $format = new PackFormat;
        foreach (['decode', 'decodeShippedSource'] as $method) {
            $this->reject(fn () => $format->$method(str_repeat(' ', PackFormat::MAX_BYTES + 1)), 'language_pack_size_or_encoding');
            $this->reject(fn () => $format->$method('{"bad":"'.chr(255).'"}'), 'language_pack_size_or_encoding');
            $this->reject(fn () => $format->$method('{"a":{"same":1,"s\\u0061me":2}}'), 'language_pack_duplicate_key');
            $this->reject(fn () => $format->$method('{"messages":{},"messages":{}}'), 'language_pack_duplicate_key');
            $this->reject(fn () => $format->$method('{"broken":NaN}'), 'language_pack_invalid_json');
            $this->reject(fn () => $format->$method(str_repeat('{"a":', 18).'0'.str_repeat('}', 18)), 'language_pack_structure_limit');
        }
    }

    public function test_actual_registry_fixed_path_loads_large_source_and_preserves_store_message_and_alias_limits(): void
    {
        $previous = Container::getInstance();
        $root = sys_get_temp_dir().'/aiblue-source-catalog-'.bin2hex(random_bytes(8));
        mkdir($root.'/catalogs', 0700, true);
        $path = $root.'/catalogs/community.source.json';
        $app = new Application;
        $app->useLangPath($root);
        Container::setInstance($app);
        try {
            file_put_contents($path, $this->source());
            $registry = new CatalogRegistry;
            $this->assertCount(4000, $registry->sources()['community']);
            $this->assertCount(6200, $registry->aliases()['community']);
            $this->assertSame('message.0', $registry->aliases()['community']['Public label alias 0']);
            file_put_contents($path, $this->source(5001, 0));
            $this->reject(fn () => (new CatalogRegistry)->sources(), 'language_namespace_invalid_or_registered');
            file_put_contents($path, '{"schema_version":1,"catalog_version":1,"namespace":"community","messages":{"key":"Source"},"aliases":{"alias":"missing"}}');
            $this->reject(fn () => (new CatalogRegistry)->sources(), 'language_alias_invalid');
        } finally {
            Container::setInstance($previous);
            unlink($path);
            rmdir($root.'/catalogs');
            rmdir($root);
        }
    }

    public function test_runtime_source_callsite_is_fixed_and_external_import_uses_standard_decode_without_budget_parameter(): void
    {
        $root = dirname(__DIR__, 2);
        $loader = file_get_contents($root.'/app/Platform/Localization/CatalogRegistry.php');
        $imports = file_get_contents($root.'/app/Platform/Localization/LanguagePacks.php');
        $this->assertSame(1, substr_count($loader, '->decodeShippedSource('));
        $this->assertStringContainsString("->decodeShippedSource((string) file_get_contents(lang_path('catalogs/community.source.json')))", $loader);
        $this->assertStringNotContainsString('decodeShippedSource', $imports);
        $this->assertStringContainsString('$p = $this->format->decode($raw);', $imports);
        $this->assertStringContainsString('$p = app(PackFormat::class)->decode($raw);', $loader);
        $this->assertStringContainsString("->decode((string) file_get_contents(lang_path('catalogs/packs.json')))", $loader);
        $this->assertSame(1, (new ReflectionMethod(PackFormat::class, 'decode'))->getNumberOfParameters());
        $this->assertTrue((new ReflectionMethod(PackFormat::class, 'decodeBounded'))->isPrivate());
    }
}
