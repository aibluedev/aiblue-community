<?php

namespace App\Platform\Identity;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Bounded RFC-style data only. Nothing in a CSV can grant a role or run code. */
final class UserCsvFormat
{
    public const MAX_BYTES = 1048576;

    public const MAX_ROWS = 500;

    public const MAX_EXPORT_ROWS = 5000;

    public const EXPORT_COLUMNS = ['name', 'email', 'account_status', 'role', 'language'];

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }

    /** fgetcsv tolerates malformed closing quotes; reject those before parsing. */
    private function validateQuotes(string $text, string $delimiter): void
    {
        $state = 'start';
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $c = $text[$i];
            if ($state === 'quoted') {
                if ($c === '"') {
                    $state = 'closed';
                }

                continue;
            }
            if ($state === 'closed' && $c === '"') {
                $state = 'quoted';

                continue;
            }
            if ($c === $delimiter || $c === "\n" || $c === "\r") {
                if ($c === "\r" && ($text[$i + 1] ?? '') !== "\n") {
                    $this->invalid('csv_line_endings');
                }
                $state = 'start';
            } elseif ($state === 'start' && $c === '"') {
                $state = 'quoted';
            } elseif ($state === 'closed' || $c === '"') {
                $this->invalid('csv_malformed_quotes');
            } else {
                $state = 'plain';
            }
        }
        if ($state === 'quoted') {
            $this->invalid('csv_malformed_quotes');
        }
    }

    /** @return list<array{number:int,email:string,name:string,role:string,status:string,error:?string}> */
    public function decode(string $text, string $delimiter, string $duplicates): array
    {
        if (! in_array($delimiter, [',', ';'], true) || ! in_array($duplicates, ['skip', 'reject'], true)) {
            $this->invalid('csv_policy_required');
        }
        if (strlen($text) > self::MAX_BYTES) {
            $this->invalid('csv_file_too_large');
        }
        if (! mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
            $this->invalid('csv_utf8_required');
        }
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
        $this->validateQuotes($text, $delimiter);
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('csv_stream_unavailable');
        }
        try {
            fwrite($stream, $text);
            rewind($stream);
            $first = fgetcsv($stream, null, $delimiter, '"', '');
            if (! $first) {
                $this->invalid('csv_header_required');
            }
            $header = array_map(fn ($value) => strtolower(trim($value ?? '')), $first);
            if (! in_array('email', $header, true) || count(array_unique($header)) !== count($header) || array_diff($header, ['email', 'name', 'role']) !== []) {
                $this->invalid('csv_columns_invalid');
            }
            $rows = [];
            $seen = [];
            $number = 1;
            while (($fields = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
                $number++;
                if ($fields === [null]) {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    $this->invalid('csv_rows_exceeded');
                }
                $validCount = count($fields) === count($header);
                $row = $validCount ? array_combine($header, $fields) : [];
                $email = Str::lower(trim($row['email'] ?? ''));
                $name = trim($row['name'] ?? '');
                $role = trim($row['role'] ?? 'member');
                $error = ! $validCount ? 'csv_column_count' : (Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:255']])->fails() ? 'csv_invalid_email' : (mb_strlen($name) > 120 ? 'csv_name_too_long' : ($role !== 'member' ? 'csv_member_only' : null)));
                $status = 'ready';
                if (! $error && isset($seen[$email])) {
                    $status = $duplicates === 'skip' ? 'duplicate_skipped' : 'invalid';
                    if ($duplicates === 'reject') {
                        $error = 'csv_duplicate_email';
                    }
                }
                $seen[$email] = true;
                $rows[] = ['number' => $number, 'email' => $email, 'name' => $name, 'role' => 'member', 'status' => $error ? 'invalid' : $status, 'error' => $error];
            }
            if ($rows === []) {
                $this->invalid('csv_rows_required');
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    public function spreadsheetText(string $value): string
    {
        return preg_match('/\A(?:[\t\r\n]|[\s\x{FEFF}]*[=+@＝＋－＠-])/u', $value) ? "'".$value : $value;
    }

    /** @param list<array<string,string>> $rows */
    public function encode(array $rows, string $delimiter = ','): string
    {
        abort_unless(in_array($delimiter, [',', ';'], true) && count($rows) <= self::MAX_EXPORT_ROWS, 422, 'csv_export_bound_exceeded');
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('csv_stream_unavailable');
        }
        try {
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, self::EXPORT_COLUMNS, $delimiter, '"', '', "\r\n");
            foreach ($rows as $row) {
                $values = array_map(fn ($column) => $this->spreadsheetText($row[$column] ?? ''), self::EXPORT_COLUMNS);
                fputcsv($stream, $values, $delimiter, '"', '', "\r\n");
            }
            rewind($stream);
            $csv = stream_get_contents($stream);
            if ($csv === false) {
                throw new \RuntimeException('csv_stream_unavailable');
            }

            return $csv;
        } finally {
            fclose($stream);
        }
    }
}
