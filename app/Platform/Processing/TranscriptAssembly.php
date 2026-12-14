<?php

namespace App\Platform\Processing;

/** Conservative presentation join. Raw per-segment transcripts are never rewritten. */
final class TranscriptAssembly
{
    /** @param list<array<string,mixed>> $segments
     * @return array{text:string,boundaries:list<array<string,mixed>>} */
    public function join(array $segments): array
    {
        $text = '';
        $previousEnd = null;
        $boundaries = [];
        foreach ($segments as $segment) {
            if (! is_string($segment['transcript'] ?? null) || trim($segment['transcript']) === '') {
                $previousEnd = null;

                continue;
            }
            $part = trim($segment['transcript']);
            $removed = 0;
            if ($previousEnd !== null && $previousEnd > $segment['start_seconds']) {
                // Only an exact multi-word boundary match in overlapping source audio.
                $prefix = preg_split('/\s+/u', $part, 31, PREG_SPLIT_NO_EMPTY) ?: [];
                $prefix = array_slice($prefix, 0, 30);
                for ($n = count($prefix); $n >= 3; $n--) {
                    $candidate = implode(' ', array_slice($prefix, 0, $n));
                    if (strlen($candidate) < 20 || ! str_ends_with($text, $candidate)) {
                        continue;
                    }
                    // Spacing must also match byte-for-byte; no fuzzy/case/punctuation deletion.
                    if (str_starts_with($part, $candidate)) {
                        $removed = strlen($candidate);
                        $part = ltrim(substr($part, $removed));
                        break;
                    }
                }
                $boundaries[] = ['ordinal' => $segment['ordinal'], 'overlap_seconds' => $previousEnd - $segment['start_seconds'], 'exact_duplicate_bytes_removed' => $removed, 'review_recommended' => true];
            }
            $text .= ($text !== '' && $part !== '' ? "\n\n" : '').$part;
            $previousEnd = $segment['end_seconds'];
        }

        return ['text' => $text, 'boundaries' => $boundaries];
    }
}
