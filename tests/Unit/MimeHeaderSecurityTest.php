<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Component\Mime\Header\ParameterizedHeader;

/** Release regression for CVE-2026-45070; exercise the installed dependency. */
class MimeHeaderSecurityTest extends TestCase
{
    /** @return array<string,array{string}> */
    public static function invalidNames(): array
    {
        return [
            'CRLF injection' => ["filename\r\nX-Injected: yes"],
            'space' => ['file name'],
            'separator' => ['filename;unsafe'],
            'non-ASCII' => ['nomeção'],
        ];
    }

    #[DataProvider('invalidNames')]
    public function test_untrusted_parameter_names_are_rejected(string $name): void
    {
        $this->expectException(RfcComplianceException::class);
        $header = new ParameterizedHeader('Content-Disposition', 'attachment');
        $header->setParameter($name, 'synthetic.txt');
        $header->toString();
    }

    public function test_legitimate_portuguese_filename_remains_supported(): void
    {
        $header = new ParameterizedHeader('Content-Disposition', 'attachment', ['filename' => 'relatório.txt']);
        $this->assertSame('relatório.txt', $header->getParameter('filename'));
        $this->assertStringContainsString('filename', $header->toString());
        $this->assertStringNotContainsString('X-Injected:', $header->toString());
    }
}
