<?php

namespace App\Platform\Documents;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Illuminate\Support\Str;
use League\CommonMark\GithubFlavoredMarkdownConverter;

/** Routes authorized revision derivatives through the offline Word worker. */
final class RevisionExport
{
    private const MAX_BYTES = 8 * 1024 * 1024;

    private const MARKUP = [
        'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote',
        'strong', 'em', 'del', 'code', 'pre', 'table', 'thead', 'tbody', 'tr', 'th', 'td',
    ];

    public function available(): bool
    {
        $heartbeat = @filemtime(storage_path('app/parser-word/word-heartbeat'));

        return $heartbeat !== false && $heartbeat >= time() - 35;
    }

    public function convert(string $markdown, string $format): string
    {
        abort_unless(in_array($format, ['pdf', 'docx'], true), 422);
        $html = $this->html($markdown);
        $root = storage_path('app/parser-word/exports');
        abort_unless(is_dir($root) || @mkdir($root, 0700) || is_dir($root), 503, 'document_export_unavailable');
        $lock = @fopen($root.'/conversion.lock', 'c');
        abort_if($lock === false, 503, 'document_export_unavailable');
        $job = $root.'/'.Str::uuid().'.'.$format;
        try {
            abort_unless(flock($lock, LOCK_EX | LOCK_NB), 503, 'document_export_busy');
            abort_unless(@file_put_contents($job.'.input', $html) === strlen($html)
                && @chmod($job.'.input', 0600)
                && @rename($job.'.input', $job.'.request'), 503, 'document_export_unavailable');
            $deadline = hrtime(true) + 25_000_000_000;
            do {
                clearstatcache();
                abort_if(is_file($job.'.failed'), 503, 'document_export_failed');
                if (is_file($job.'.result')) {
                    $bytes = @file_get_contents($job.'.result', length: self::MAX_BYTES + 1);
                    abort_unless(is_string($bytes) && strlen($bytes) <= self::MAX_BYTES
                        && str_starts_with($bytes, $format === 'pdf' ? '%PDF-' : "PK\x03\x04"), 503, 'document_export_failed');

                    return $bytes;
                }
                usleep(100_000);
            } while (hrtime(true) < $deadline);
            abort(503, 'document_export_unavailable');
        } finally {
            foreach (['.input', '.request', '.result', '.failed'] as $suffix) {
                @unlink($job.$suffix);
            }
            fclose($lock);
        }
    }

    public function html(string $markdown): string
    {
        abort_if((bool) preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', $markdown), 422, 'document_export_unsupported_text');
        $converter = new GithubFlavoredMarkdownConverter([
            'html_input' => 'escape', 'allow_unsafe_links' => false,
            'max_nesting_level' => 32, 'max_delimiters_per_line' => 1024,
        ]);
        $fragment = (string) $converter->convert($markdown);
        $dom = new DOMDocument;
        abort_unless($dom->loadHTML('<html><head><meta charset="UTF-8"></head><body>'.$fragment.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING), 422, 'document_export_unsupported_text');
        $html = '<!doctype html><html><head><meta charset="UTF-8"><style>'
            .'body { font-family: "DejaVu Sans", "Noto Sans", "Noto Sans CJK SC", sans-serif; font-size: 11pt; } '
            .'pre, code { font-family: "DejaVu Sans Mono", "Noto Sans Mono CJK SC", monospace; } '
            .'th, td { border: 1px solid #888; padding: 4px; }'
            .'</style></head><body>'.$this->render($dom->getElementsByTagName('body')->item(0)).'</body></html>';
        abort_if(strlen($html) > 1024 * 1024, 422, 'document_export_unsupported_text');

        return $html;
    }

    private function render(?DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return htmlspecialchars($node->data, ENT_QUOTES, 'UTF-8');
        }
        if (! $node instanceof DOMElement) {
            return '';
        }
        $tag = $node->tagName;
        if ($tag === 'img') {
            return htmlspecialchars($node->getAttribute('alt'), ENT_QUOTES, 'UTF-8');
        }
        if ($tag === 'input') {
            return $node->hasAttribute('checked') ? '[x] ' : '[ ] ';
        }
        if (in_array($tag, ['br', 'hr'], true)) {
            return '<'.$tag.'>';
        }
        $body = '';
        foreach ($node->childNodes as $child) {
            $body .= $this->render($child);
        }
        if (! in_array($tag, self::MARKUP, true)) {
            return $body;
        }
        $start = $tag === 'ol' && $node->hasAttribute('start') ? ' start="'.(int) $node->getAttribute('start').'"' : '';

        return '<'.$tag.$start.'>'.$body.'</'.$tag.'>';
    }
}
