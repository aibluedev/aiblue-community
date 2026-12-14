<?php

namespace Tests\Unit;

use App\Platform\Localization\PackFormat;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class LanguagePackFormatTest extends TestCase
{
    private function pack(): array
    {
        return ['schema_version' => 1, 'catalog_version' => 1, 'locale' => 'pt_BR', 'native_name' => 'Português (Brasil)', 'direction' => 'ltr', 'fallback' => 'en', 'messages' => ['community' => ['welcome' => 'Olá, :name!']], 'source_hashes' => ['community' => ['welcome' => hash('sha256', 'Hello, :name!')]]];
    }

    public function test_round_trip_and_source_change_review_without_silently_removing_obsolete_keys(): void
    {
        $f = new PackFormat;
        $p = $this->pack();
        $this->assertSame($p, $f->decode(json_encode($p, JSON_THROW_ON_ERROR)));
        $p['messages']['community']['old'] = 'Versão antiga';
        $p['source_hashes']['community']['old'] = str_repeat('a', 64);
        $r = $f->validate($p, ['community' => ['welcome' => 'Welcome, :name!', 'new' => 'New']]);
        $this->assertSame(['community.welcome'], $r['review']);
        $this->assertSame(['community.old'], $r['obsolete']);
        $this->assertSame(['community.new'], $r['missing']);
        $this->assertSame(1, $r['translated']);
        $this->assertSame(2, $r['total']);
    }

    public function test_duplicate_keys_are_rejected_including_unicode_escape_aliases_and_nested_objects(): void
    {
        foreach (['{"locale":"en","loc\\u0061le":"ar"}', '{"a":{"same":1,"same":2}}', '{"a":[{"x":1,"x":2}]}'] as $raw) {
            try {
                (new PackFormat)->decode($raw);
                $this->fail('Duplicate key accepted');
            } catch (InvalidArgumentException $e) {
                $this->assertSame('language_pack_duplicate_key', $e->getMessage());
            }
        }
        $this->assertSame(['a' => ['x' => 1], 'b' => ['x' => 2]], (new PackFormat)->decode('{"a":{"x":1},"b":{"x":2}}'));
        $this->assertSame(['escaped' => '"value": not a key'], (new PackFormat)->decode('{"escaped":"\\"value\\": not a key"}'));
    }

    public function test_invalid_encoding_size_syntax_and_nonobjects_are_refused(): void
    {
        foreach (['[]', 'null', '{', '{"x":NaN}', '{"x":"'.chr(255).'"}', str_repeat(' ', PackFormat::MAX_BYTES + 1)] as $raw) {
            try {
                (new PackFormat)->decode($raw);
                $this->fail('Invalid pack accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_structural_expansion_is_rejected_before_decoding_and_empty_template_entries_are_missing(): void
    {
        $f = new PackFormat;
        try {
            $f->decode('{"values":['.str_repeat('0,', PackFormat::MAX_TOKENS).'0]}');
            $this->fail('Unbounded structure accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('language_pack_structure_limit', $e->getMessage());
        }
        $p = $this->pack();
        $p['messages']['community']['welcome'] = '';
        $r = $f->validate($p, ['community' => ['welcome' => 'Hello, :name!']]);
        $this->assertSame(['community.welcome'], $r['missing']);
    }

    public function test_generated_catalog_and_packs_are_data_with_valid_source_hashes_and_preserved_placeholders(): void
    {
        $root = dirname(__DIR__, 2);
        $f = new PackFormat;
        $catalog = $f->decodeShippedSource(file_get_contents($root.'/lang/catalogs/community.source.json'));
        $this->assertGreaterThan(1800, count($catalog['messages']));
        foreach (['processing_budget_exhausted', 'transcription_file_limit', 'transcription_worker_unavailable'] as $code) {
            $this->assertNotSame($code, $catalog['messages'][$catalog['aliases'][$code]]);
        }
        foreach (glob($root.'/lang/packs/*.json') as $path) {
            $p = $f->decode(file_get_contents($path));
            $r = $f->validate($p, ['community' => $catalog['messages']]);
            $this->assertSame([], $r['review']);
            $this->assertSame([], $r['obsolete']);
        }
    }

    public function test_metadata_namespaces_schema_types_and_path_keys_are_validated(): void
    {
        $changes = [
            ['locale', '../../en'], ['native_name', '<script>'], ['schema_version', 2],
            ['direction', 'auto'], ['fallback', 'pt_BR'], ['executable', 'php'],
            ['messages', ['unknown' => ['key' => 'x']]],
            ['messages', ['community' => ['../key' => 'x']]],
            ['messages', ['community' => ['welcome' => ['wrong' => 'type']]]],
            ['messages', ['community' => ['welcome' => str_repeat('x', 12001)]]],
            ['source_hashes', ['community' => ['welcome' => 'wrong']]],
        ];
        foreach ($changes as [$key, $value]) {
            $p = $this->pack();
            $p[$key] = $value;
            try {
                (new PackFormat)->validate($p, ['community' => ['welcome' => 'Hello, :name!']]);
                $this->fail('Invalid metadata accepted: '.$key);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_placeholders_and_laravel_choice_syntax_remain_data_and_must_be_preserved(): void
    {
        $f = new PackFormat;
        $f->message('Olá, :name! {count}', 'Hello, :name! {count}');
        $f->message('{0} Nenhum|{1} Um|[2,*] Muitos', '{0} None|{1} One|[2,*] Many');
        foreach ([['<script>alert(1)</script>', 'Source'], ['[run](javascript:alert)', 'Source'], ['Missing', 'Hello, :name'], ['Hi :other', 'Hello :name'], ['{count, plural, one {a} other {b}}', 'Source'], ['{0} Nenhum|[wrong] Erro', '{0} None|[1,*] Many'], ['Only one', 'One|Many']] as [$value, $source]) {
            try {
                $f->message($value, $source);
                $this->fail('Invalid placeholders/expression accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->addToAssertionCount(2);
    }
}
