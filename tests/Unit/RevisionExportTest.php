<?php

namespace Tests\Unit;

use App\Platform\Documents\RevisionExport;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class RevisionExportTest extends TestCase
{
    public function test_rendering_keeps_document_structure_without_external_resources(): void
    {
        $html = (new RevisionExport)->html(<<<'MARKDOWN'
            # Relatório — Zürich

            Ação em **negrito** e *itálico*.

            3. Primeiro
            4. Segundo

            | Cidade | Valor |
            |---|---|
            | Lisboa | Δ |

            ![Imagem privada](file:///etc/passwd)

            [Fonte](https://example.invalid/secret)

            <script>simulated()</script>
            MARKDOWN);

        foreach (['<h1>Relatório — Zürich</h1>', '<strong>negrito</strong>', '<em>itálico</em>', '<ol start="3">', '<table>', '<td>Lisboa</td>', '<td>Δ</td>', 'Imagem privada', 'Fonte'] as $visible) {
            $this->assertStringContainsString($visible, $html);
        }
        foreach (['<img', '<script', 'href=', 'file://', 'example.invalid'] as $resource) {
            $this->assertStringNotContainsString($resource, $html);
        }
    }

    public function test_unrepresentable_control_text_is_refused_instead_of_removed(): void
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('document_export_unsupported_text');
        (new RevisionExport)->html("before\x01after");
    }
}
