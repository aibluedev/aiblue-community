<?php

namespace Tests\Unit;

use App\Platform\AI\DocumentIntent;
use PHPUnit\Framework\TestCase;

final class DocumentIntentTest extends TestCase
{
    public function test_only_explicit_current_document_requests_form_cards_regardless_of_length(): void
    {
        foreach (['Olá!', str_repeat('Informação comum. ', 1000), 'Não crie um relatório. Apenas diga olá.', 'Qual é o relatório?'] as $text) {
            $this->assertNull(DocumentIntent::resolve($text, null));
        }
        foreach (['Crie um relatório curto sobre planejamento.', 'Please write a report on testing.', 'Prepare uma proposta de teste.'] as $text) {
            $this->assertSame('explicit_current_user_document_request', DocumentIntent::resolve($text, null)['source']);
        }
        foreach (['Redija um contrato de serviço', 'Revise o contrato anexo', 'Draft a contract', 'Rewrite the article'] as $drafting) {
            $this->assertNotNull(DocumentIntent::resolve($drafting, null));
        }
        $this->assertNull(DocumentIntent::resolve('Write a report.', 'message'));
        $this->assertSame('composer_document_request', DocumentIntent::resolve('An unusual format', 'document')['source']);
    }
}
