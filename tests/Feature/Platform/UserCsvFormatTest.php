<?php

namespace Tests\Feature\Platform;

use App\Platform\Identity\UserCsvFormat;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class UserCsvFormatTest extends TestCase
{
    public function test_unicode_bom_delimiters_and_quoted_fields_are_preserved(): void
    {
        $format = new UserCsvFormat;
        $rows = $format->decode("\xEF\xBB\xBFemail;name;role\r\nANA@example.test;\"Ana; da \"\"Silva\"\"\";member\r\n", ';', 'skip');
        $this->assertCount(1, $rows);
        $this->assertSame('ana@example.test', $rows[0]['email']);
        $this->assertSame('Ana; da "Silva"', $rows[0]['name']);
        $this->assertSame('ready', $rows[0]['status']);
        $rows = $format->decode("email,name\na@example.test,\"João, André\nLinha 2\"\n", ',', 'reject');
        $this->assertSame("João, André\nLinha 2", $rows[0]['name']);
    }

    public function test_duplicate_policy_is_explicit_and_rows_do_not_allow_admin_roles(): void
    {
        $format = new UserCsvFormat;
        $csv = "email,name,role\na@example.test,A,member\nA@example.test,A,member\nb@example.test,B,admin\ninvalid,C,member\n";
        $rows = $format->decode($csv, ',', 'skip');
        $this->assertSame('duplicate_skipped', $rows[1]['status']);
        $this->assertSame('csv_member_only', $rows[2]['error']);
        $this->assertSame('csv_invalid_email', $rows[3]['error']);
        $this->assertSame('csv_duplicate_email', $format->decode($csv, ',', 'reject')[1]['error']);
    }

    public function test_malformed_quotes_unknown_columns_and_resource_bounds_are_rejected(): void
    {
        $format = new UserCsvFormat;
        foreach ([
            "email,name\na@example.test,\"unclosed",
            "email,name\na@example.test,\"closed\"junk\n",
            "email,name\na@example.test,ba\"d\n",
            "email,password\na@example.test,secret\n",
            "email,email\na@example.test,a@example.test\n",
            "email,name\na@example.test,\xFF\n",
            "email,name\rfoo,bar\r",
            "email,name\n".str_repeat("a@example.test,A\n", 501),
            str_repeat('a', UserCsvFormat::MAX_BYTES + 1),
        ] as $input) {
            try {
                $format->decode($input, ',', 'reject');
                $this->fail('Invalid CSV accepted');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('file', $error->errors());
            }
        }
    }

    public function test_export_has_only_safe_columns_and_escapes_spreadsheet_formulas(): void
    {
        $format = new UserCsvFormat;
        $csv = $format->encode([['name' => '=HYPERLINK("https://invalid.example")', 'email' => 'a@example.test', 'account_status' => 'active', 'role' => 'member', 'language' => 'pt_BR', 'password' => 'must-not-export', 'api_key' => 'must-not-export']]);
        $this->assertStringStartsWith("\xEF\xBB\xBFname,email,account_status,role,language\r\n", $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('must-not-export', $csv);
        foreach (['+SUM(1)', '-1+2', '@SUM(1)', "\tformula", '  =1', "\u{00A0}=1", '＝1+2', '＋1', '－1', '＠SUM(1)'] as $value) {
            $this->assertSame("'".$value, $format->spreadsheetText($value));
        }
        $this->assertSame('João', $format->spreadsheetText('João'));
    }
}
