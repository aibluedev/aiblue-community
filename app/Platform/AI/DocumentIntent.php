<?php

namespace App\Platform\AI;

/** Current user intent only: never infer document status from output length or historical instructions. */
final class DocumentIntent
{
    /** @return array{title:string,source:string}|null */
    public static function resolve(string $input, ?string $format): ?array
    {
        if ($format === 'message') {
            return null;
        }
        $explicit = $format === 'document';
        $request = preg_replace('/\A\s*(?:por favor[, :]?\s*|please[, :]?\s*)/iu', '', $input);
        $named = preg_match('/\A\s*(?:crie|criar|escreva|elabore|prepare|gere|redija|revise|reescreva|create|write|draft|prepare|generate|revise|rewrite)\s+(?:(?:um|uma|o|a|an?|the)\s+)?(?:(?:markdown|word|pdf|docx)\s+)?(?:relatório|relatorio|documento|artigo|proposta|plano|contrato|report|document|article|proposal|plan|contract|pdf|docx)\b/iu', $request) === 1;
        if (! $explicit && ! $named) {
            return null;
        }

        return ['title' => mb_substr(trim(preg_replace('/\s+/u', ' ', $input)), 0, 120), 'source' => $explicit ? 'composer_document_request' : 'explicit_current_user_document_request'];
    }
}
