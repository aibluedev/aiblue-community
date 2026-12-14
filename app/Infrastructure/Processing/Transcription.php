<?php

namespace App\Infrastructure\Processing;

use Illuminate\Support\Facades\Http;

final class Transcription
{
    /** @return array<string,mixed> */
    public function execute(\stdClass $cfg, string $key, string $bytes, string $extension, int $seconds, string $language = 'auto', int $reserve = 121, bool $recording = false): array
    {
        $body = ['model' => $cfg->model];
        if ($language !== 'auto') {
            // gpt-transcribe uses plural languages[], not the legacy language parameter.
            abort_unless(in_array($language, ['en', 'pt', 'es', 'fr', 'it', 'de', 'ru', 'ar', 'hi', 'zh-cn'], true), 422, 'transcription_language_unsupported');
            $body['languages[]'] = $language;
        }
        $r = Http::withToken($key)->acceptJson()->timeout($reserve > 121 ? 180 : 90)->connectTimeout(10)->attach('file', $bytes, 'recording.'.$extension, ['Content-Type' => 'audio/wav'])->post('https://api.openai.com/v1/audio/transcriptions', $body);
        if (! $r->successful()) {
            return ['state' => in_array($r->status(), [400, 401, 403, 404, 413, 422, 429], true) ? 'failed' : 'reconciling', 'error' => 'transcription_http_'.$r->status()];
        }
        $b = $r->json();
        $reported = $b['usage']['seconds'] ?? null;
        $textValid = is_string($b['text'] ?? null) && strlen($b['text']) <= 64000 && mb_check_encoding($b['text'], 'UTF-8');
        $receipt = [];
        foreach (['seconds', 'input_tokens', 'output_tokens', 'total_tokens'] as $field) {
            $value = $b['usage'][$field] ?? null;
            if (is_numeric($value) && is_finite((float) $value) && (float) $value >= 0) {
                $receipt[$field] = $value;
            }
        }
        $languages = [];
        foreach (array_slice(is_array($b['languages'] ?? null) ? $b['languages'] : [], 0, 16) as $item) {
            if (is_array($item) && is_string($item['code'] ?? null) && preg_match('/\A[a-z]{2,3}(?:-[a-z]{2,4})?\z/i', $item['code'])) {
                $languages[] = $item['code'];
            }
        }
        $result = ['text' => $textValid ? $b['text'] : '', 'languages' => $languages, 'language_basis' => 'provider_reported', 'requested_language' => $language, 'usage_receipt' => $receipt];

        if (! is_numeric($reported) || ! is_finite((float) $reported) || (float) $reported < 0 || (float) $reported > $reserve) {
            return ['state' => 'reconciling', 'error' => 'voice_usage_unknown', 'result' => $result, 'usage' => $b['usage'] ?? []];
        }

        $coverageMismatch = $recording && (float) $reported < max(0, $seconds - 1);

        return ['state' => $textValid ? ($coverageMismatch ? 'partial' : 'completed') : 'failed', 'error' => ! $textValid ? 'transcription_response_invalid' : ($coverageMismatch ? 'transcription_duration_receipt_mismatch' : null), 'result' => $result, 'units' => (int) ceil((float) $reported), 'usage' => [...$b['usage'], 'validated_audio_seconds' => $seconds], 'basis' => 'provider_reported_seconds'];
    }
}
