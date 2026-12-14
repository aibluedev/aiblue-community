<?php

namespace App\Platform\AI;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Parser\MarkdownParser;
use RuntimeException;
use stdClass;

/** Derived content only. The caller MUST authorize the original run and live sources first. */
final class RichResponseProjection
{
    private const CONTRACT_SHA256 = '24c98025b31fd91605fe6a6a9b054eaeb10f1359758d36b1aa39e95ed1354817';

    private ?stdClass $contract = null;

    private function contract(): stdClass
    {
        if ($this->contract !== null) {
            return $this->contract;
        }
        // resources is an existing runtime COPY boundary in both editions; never a remote schema.
        $raw = @file_get_contents(dirname(__DIR__, 3).'/resources/js/lib/rich-response/rich-block.schema.json');
        if (! is_string($raw) || ! hash_equals(self::CONTRACT_SHA256, hash('sha256', $raw))) {
            throw new RuntimeException('rich_contract_integrity_required');
        }

        return $this->contract = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
    }

    /** Strict duplicate/prototype-safe JSON, then the exact bundled schema and semantics. */
    public function validate(string $raw): ?stdClass
    {
        if (strlen($raw) > 32768) {
            return null;
        }
        $contract = $this->contract();
        try {
            $value = $this->strictJson($raw);
            if (! $this->matches($value, $contract) || ! $this->semantic($value)) {
                return null;
            }

            return $value;
        } catch (\Throwable) {
            return null;
        }
    }

    private function strictJson(string $raw): mixed
    {
        if (! json_validate($raw)) {
            throw new RuntimeException('rich_json_invalid');
        }
        $at = 0;
        $length = strlen($raw);
        $space = static function () use (&$at, $raw, $length): void {
            while ($at < $length && str_contains(" \t\r\n", $raw[$at])) {
                $at++;
            }
        };
        $string = static function () use (&$at, $raw, $length): string {
            $start = $at++;
            while ($at < $length) {
                $char = $raw[$at++];
                if ($char === '"') {
                    return json_decode(substr($raw, $start, $at - $start), true, 8, JSON_THROW_ON_ERROR);
                }
                if ($char === '\\') {
                    $at++;
                }
            }
            throw new RuntimeException('rich_json_invalid');
        };
        $parse = null;
        $parse = static function (int $depth) use (&$parse, &$at, $space, $string, $raw): mixed {
            if ($depth > 8) {
                throw new RuntimeException('rich_depth_invalid');
            }
            $space();
            $char = $raw[$at] ?? '';
            if ($char === '"') {
                return $string();
            }
            if ($char === '{') {
                $at++;
                $value = new stdClass;
                $space();
                if (($raw[$at] ?? '') === '}') {
                    $at++;

                    return $value;
                }
                while (true) {
                    $space();
                    $key = $string();
                    if (in_array($key, ['__proto__', 'constructor', 'prototype'], true) || property_exists($value, $key)) {
                        throw new RuntimeException('rich_key_invalid');
                    }
                    $space();
                    $at++; // json_validate already proved ':' at this position.
                    $value->{$key} = $parse($depth + 1);
                    $space();
                    if ($raw[$at++] === '}') {
                        return $value;
                    }
                }
            }
            if ($char === '[') {
                $at++;
                $value = [];
                $space();
                if (($raw[$at] ?? '') === ']') {
                    $at++;

                    return $value;
                }
                while (true) {
                    $value[] = $parse($depth + 1);
                    $space();
                    if ($raw[$at++] === ']') {
                        return $value;
                    }
                }
            }
            foreach (['true' => true, 'false' => false, 'null' => null] as $literal => $value) {
                if (substr($raw, $at, strlen($literal)) === $literal) {
                    $at += strlen($literal);

                    return $value;
                }
            }
            if (! preg_match('/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/', substr($raw, $at), $number)) {
                throw new RuntimeException('rich_json_invalid');
            }
            $at += strlen($number[0]);
            $value = json_decode($number[0], true, 8, JSON_THROW_ON_ERROR);
            if (is_float($value) && ! is_finite($value)) {
                throw new RuntimeException('rich_number_invalid');
            }

            return $value;
        };
        $value = $parse(0);
        $space();
        if ($at !== $length) {
            throw new RuntimeException('rich_json_invalid');
        }

        return $value;
    }

    private function matches(mixed $value, stdClass $rule): bool
    {
        if (isset($rule->{'$ref'})) {
            $reference = $rule->{'$ref'};
            if (! str_starts_with($reference, '#/$defs/')) {
                return false;
            }
            $key = substr($reference, 8);
            $definition = $this->contract()->{'$defs'}->{$key} ?? null;

            return $definition instanceof stdClass && $this->matches($value, $definition);
        }
        if (isset($rule->oneOf) && count(array_filter($rule->oneOf, fn ($entry) => $this->matches($value, $entry))) !== 1) {
            return false;
        }
        if (isset($rule->anyOf) && ! array_filter($rule->anyOf, fn ($entry) => $this->matches($value, $entry))) {
            return false;
        }
        if (property_exists($rule, 'const') && $rule->const !== $value) {
            return false;
        }
        if (isset($rule->enum) && ! in_array($value, $rule->enum, true)) {
            return false;
        }
        if (isset($rule->type)) {
            $valid = match ($rule->type) {
                'object' => $value instanceof stdClass,
                'array' => is_array($value),
                'string' => is_string($value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'null' => $value === null,
                default => false,
            };
            if (! $valid) {
                return false;
            }
        }
        if ($value instanceof stdClass) {
            foreach ($rule->required ?? [] as $key) {
                if (! property_exists($value, $key)) {
                    return false;
                }
            }
            foreach ((array) $value as $key => $child) {
                $property = $rule->properties->{$key} ?? null;
                if ($property !== null ? ! $this->matches($child, $property) : ($rule->additionalProperties ?? null) === false) {
                    return false;
                }
            }
        }
        if (is_array($value)) {
            if (count($value) < ($rule->minItems ?? 0) || count($value) > ($rule->maxItems ?? PHP_INT_MAX)) {
                return false;
            }
            if (($rule->uniqueItems ?? false) && count(array_unique(array_map(fn ($v) => json_encode($v, JSON_THROW_ON_ERROR), $value))) !== count($value)) {
                return false;
            }
            if (isset($rule->items)) {
                foreach ($value as $child) {
                    if (! $this->matches($child, $rule->items)) {
                        return false;
                    }
                }
            }
        }
        if (is_string($value)) {
            $length = mb_strlen($value, 'UTF-8');
            if ($length < ($rule->minLength ?? 0) || $length > ($rule->maxLength ?? PHP_INT_MAX)) {
                return false;
            }
            if (isset($rule->pattern) && preg_match('~'.$rule->pattern.'~uD', $value) !== 1) {
                return false;
            }
        }
        if (is_int($value) || is_float($value)) {
            if (! is_finite((float) $value) || $value < ($rule->minimum ?? -INF) || $value > ($rule->maximum ?? INF)) {
                return false;
            }
        }

        return true;
    }

    private function semantic(stdClass $block): bool
    {
        if ($block->type === 'cards') {
            foreach ($block->items as $item) {
                if (isset($item->progress) && ($item->progress->max <= 0 || $item->progress->value > $item->progress->max)) {
                    return false;
                }
            }
        }
        if ($block->type === 'table') {
            foreach ($block->rows as $row) {
                if (count($row) !== count($block->headers)) {
                    return false;
                }
            }
            if (isset($block->cell_semantics) && (count($block->cell_semantics) !== count($block->rows) || count(array_filter($block->cell_semantics, fn ($row) => count($row) !== count($block->headers))) > 0)) {
                return false;
            }
        }
        if ($block->type === 'chart') {
            /** @var list<stdClass> $chartSeries Validated by the schema before these relational checks. */
            $chartSeries = $block->series;
            foreach ($chartSeries as $series) {
                if (count($series->values) !== count($block->labels) || (isset($series->point_semantics) && count($series->point_semantics) !== count($series->values))) {
                    return false;
                }
            }
            $labels = array_map(fn ($series) => $series->label, $block->series);
            if (count(array_unique($labels)) !== count($labels)) {
                return false;
            }
        }
        if (! in_array($block->type, ['diagram', 'sequence'], true)) {
            return true;
        }
        $nodes = $block->type === 'diagram' ? $block->nodes : $block->participants;
        $edges = $block->type === 'diagram' ? $block->edges : $block->messages;
        $ids = array_map(fn ($node) => $node->id, $nodes);
        if (count(array_unique($ids)) !== count($ids)) {
            return false;
        }
        $incoming = array_fill_keys($ids, 0);
        $adjacency = array_fill_keys($ids, []);
        foreach ($edges as $edge) {
            if (! in_array($edge->from, $ids, true) || ! in_array($edge->to, $ids, true) || $edge->from === $edge->to) {
                return false;
            }
            $incoming[$edge->to]++;
            $adjacency[$edge->from][] = $edge->to;
        }
        if ($block->type === 'sequence') {
            return true;
        }
        $pending = array_values(array_filter($ids, fn ($id) => $incoming[$id] === 0));
        $visited = 0;
        while ($pending) {
            $id = array_pop($pending);
            $visited++;
            foreach ($adjacency[$id] as $target) {
                if (--$incoming[$target] === 0) {
                    $pending[] = $target;
                }
            }
        }

        return $visited === count($ids);
    }

    /** Same finite-number spelling as JSON.stringify for the schema's bounded numeric range. */
    private function number(int|float $value): string
    {
        if ($value == 0) {
            return '0';
        }
        $encoded = json_encode($value, JSON_THROW_ON_ERROR);
        if (! str_contains($encoded, 'e')) {
            return $encoded;
        }
        [$mantissa, $exponent] = explode('e', $encoded);
        $mantissa = preg_replace('/\.0$/', '', $mantissa);
        $power = (int) $exponent;
        if ($power < -6 || $power >= 21) {
            return $mantissa.'e'.($power >= 0 ? '+' : '').$power;
        }
        $sign = str_starts_with($mantissa, '-') ? '-' : '';
        $unsigned = ltrim($mantissa, '-');
        $dot = strpos($unsigned, '.');
        $point = ($dot === false ? strlen($unsigned) : $dot) + $power;
        $digits = str_replace('.', '', $unsigned);
        if ($point <= 0) {
            return $sign.'0.'.str_repeat('0', -$point).$digits;
        }
        if ($point >= strlen($digits)) {
            return $sign.$digits.str_repeat('0', $point - strlen($digits));
        }

        return $sign.substr($digits, 0, $point).'.'.substr($digits, $point);
    }

    private function literal(mixed $value, string $missing): string
    {
        if ($value === null) {
            return $missing;
        }
        if (is_int($value) || is_float($value)) {
            return $this->number($value);
        }
        $value = str_replace(["\r\n", "\r", "\n"], ' ', (string) $value);

        return preg_replace('/([!"#$%&\'()*+,\-.\/:;<=>?@\[\\\\\]^_`{|}~])/u', '\\\\$1', $value);
    }

    /** Explicit presentation metadata only; never infer statuses from model-authored labels. */
    private function semanticValue(mixed $value, mixed $status, string $missing): mixed
    {
        if (! is_string($status) || ! in_array($status, ['success', 'danger', 'warning', 'pending', 'info', 'neutral'], true)) {
            return $value;
        }
        $text = $value === null ? $missing : ((is_int($value) || is_float($value)) ? $this->number($value) : (string) $value);

        return $text.' ['.$status.']';
    }

    private function progressText(stdClass $item): string
    {
        return isset($item->progress) ? ' · '.$this->number($item->progress->value).' / '.$this->number($item->progress->max) : '';
    }

    private function pointSemantic(stdClass $series, int $index): ?string
    {
        return $series->point_semantics[$index] ?? $series->semantic ?? null;
    }

    public function markdown(stdClass $block, string $missing = 'Unavailable', string $references = 'Unresolved source references'): string
    {
        $literal = fn ($value) => $this->literal($value, $missing);
        $table = function (array $headers, array $rows) use ($literal): string {
            return implode("\n", ['| '.implode(' | ', array_map($literal, $headers)).' |', '| '.implode(' | ', array_fill(0, count($headers), '---')).' |', ...array_map(fn ($row) => '| '.implode(' | ', array_map($literal, $row)).' |', $rows)]);
        };
        $parts = isset($block->title) ? ['### '.$literal($block->title)] : [];
        switch ($block->type) {
            case 'callout':
                if (in_array($block->tone, ['danger', 'pending'], true)) {
                    $parts[] = $literal('['.$block->tone.']');
                }
                $parts[] = $block->body;
                break;
            case 'cards': $parts[] = implode("\n", array_map(fn ($item) => '- '.$literal($item->label).': '.$literal($this->semanticValue($item->value, $item->semantic ?? null, $missing)).$literal($this->progressText($item)).(isset($item->description) ? ' — '.$literal($item->description) : ''), $block->items));
                break;
            case 'columns': foreach ($block->panels as $item) {
                $parts[] = '#### '.$literal($item->title)."\n\n".$item->body;
            } break;
            case 'table':
                if (isset($block->caption)) {
                    $parts[] = $literal($block->caption);
                }
                $rows = [];
                foreach ($block->rows as $i => $row) {
                    $rows[] = array_map(fn ($value, $j) => $this->semanticValue($value, $block->cell_semantics[$i][$j] ?? null, $missing), $row, array_keys($row));
                }
                $parts[] = $table($block->headers, $rows);
                break;
            case 'chart':
                $parts[] = $literal($block->x_label).'; '.$literal($block->y_label).' ('.$literal($block->unit).')';
                if (isset($block->caption)) {
                    $parts[] = $literal($block->caption);
                }
                $rows = [];
                foreach ($block->labels as $index => $label) {
                    $rows[] = [$label, ...array_map(fn ($series) => $this->semanticValue($series->values[$index], $this->pointSemantic($series, $index), $missing), $block->series)];
                }
                $parts[] = $table([$block->x_label, ...array_map(fn ($series) => $series->label, $block->series)], $rows);
                break;
            case 'diagram':
                $parts[] = "Nodes:\n".implode("\n", array_map(fn ($node) => '- '.$literal($node->id).': '.$literal($this->semanticValue($node->label, $node->semantic ?? null, $missing)), $block->nodes));
                $parts[] = "Edges:\n".implode("\n", array_map(fn ($edge) => '- '.$literal($edge->from).' → '.$literal($edge->to).(isset($edge->label) ? ' — '.$literal($edge->label) : ''), $block->edges));
                break;
            case 'sequence':
                $parts[] = "Participants:\n".implode("\n", array_map(fn ($node) => '- '.$literal($node->id).': '.$literal($node->label), $block->participants));
                $messages = [];
                foreach ($block->messages as $index => $message) {
                    $messages[] = ($index + 1).'. '.$literal($message->from).' → '.$literal($message->to).': '.$literal($message->label).($message->kind === 'reply' ? ' (reply)' : '');
                }
                $parts[] = implode("\n", $messages);
                break;
            case 'timeline':
                $rows = [];
                foreach ($block->items as $index => $item) {
                    $rows[] = ($index + 1).'. '.$literal($item->label).(isset($item->when) ? ' — '.$literal($item->when) : '').(isset($item->status) ? ' ['.$literal($item->status).']' : '').': '.$literal($item->body);
                }
                $parts[] = implode("\n", $rows);
                break;
            case 'math':
                preg_match_all('/`+/', $block->expression, $runs);
                $lengths = array_map('strlen', $runs[0]);
                $fence = str_repeat('`', max([3, ...array_map(fn ($n) => $n + 1, $lengths)]));
                $parts[] = $fence."text\n".$block->expression."\n".$fence;
                break;
        }
        if (isset($block->source_refs)) {
            $parts[] = $references.': '.implode(', ', array_map($literal, $block->source_refs));
        }

        return implode("\n\n", $parts)."\n";
    }

    /** @return array{content:string,rich:bool} */
    public function project(string $source): array
    {
        if (! str_contains($source, '```aiblue-rich') && ! str_contains($source, '~~~aiblue-rich')) {
            return ['content' => $source, 'rich' => false];
        }
        $environment = new Environment(['html_input' => 'strip', 'allow_unsafe_links' => false]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $document = (new MarkdownParser($environment))->parse($source);
        $lines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $source);
        if ($lines === false) {
            // Keep the complete original text when offset extraction is unavailable.
            return ['content' => $source, 'rich' => false];
        }
        $offsets = [];
        $at = 0;
        foreach ($lines as $line) {
            $offsets[] = $at;
            $at += strlen($line);
        }
        $replacements = [];
        $bytes = 0;
        foreach ($document->children() as $node) {
            if (count($replacements) >= 24) {
                break;
            }
            if (! $node instanceof FencedCode || $node->getInfo() !== 'aiblue-rich') {
                continue;
            }
            $start = $node->getStartLine();
            $end = $node->getEndLine();
            if ($start === null || $end === null || $end <= $start || ! isset($lines[$end - 1])) {
                continue;
            }
            $opening = preg_replace('/(?:\r\n|\r|\n)\z/', '', $lines[$start - 1]);
            $closing = preg_replace('/(?:\r\n|\r|\n)\z/', '', $lines[$end - 1]);
            if (! preg_match('/^ {0,3}(`{3,}|~{3,})aiblue-rich[\t ]*$/D', $opening, $open) || ! preg_match('/^ {0,3}(`{3,}|~{3,})[\t ]*$/D', $closing, $close) || $open[1][0] !== $close[1][0] || strlen($close[1]) < strlen($open[1])) {
                continue;
            }
            $raw = $node->getLiteral();
            if (str_ends_with($raw, "\n")) {
                $raw = substr($raw, 0, -1);
            }
            if ($bytes + strlen($raw) > 131072 || ($block = $this->validate($raw)) === null) {
                continue;
            }
            $bytes += strlen($raw);
            $replacements[] = ['start' => $offsets[$start - 1], 'end' => $offsets[$end - 1] + strlen($closing), 'content' => rtrim($this->markdown($block), "\n")];
        }
        $content = $source;
        foreach (array_reverse($replacements) as $replace) {
            $content = substr($content, 0, $replace['start']).$replace['content'].substr($content, $replace['end']);
        }

        return ['content' => $content, 'rich' => (bool) $replacements];
    }
}
