<?php

namespace Tests\Unit;

use App\Platform\Commerce\Money;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function test_currency_precision_and_pt_en_display_are_exact_without_float_conversion(): void
    {
        foreach ([['1234567', 'USD', '12345.67', "USD\u{00A0}12.345,67", "USD\u{00A0}12,345.67"], ['1234567', 'JPY', '1234567', "JPY\u{00A0}1.234.567", "JPY\u{00A0}1,234,567"], ['1234567', 'KWD', '1234.567', "KWD\u{00A0}1.234,567", "KWD\u{00A0}1,234.567"], ['-1', 'BRL', '-0.01', "BRL\u{00A0}-0,01", "BRL\u{00A0}-0.01"]] as [$minor, $currency, $decimal, $pt, $en]) {
            $m = Money::fromMinor($minor, $currency);
            $this->assertSame($decimal, $m->decimal());
            $this->assertSame($pt, $m->format('pt_BR'));
            $this->assertSame($en, $m->format('en'));
            $this->assertEquals($m, Money::fromDecimal($decimal, $currency));
            $this->assertSame($minor, $m->jsonSerialize()['amount_minor']);
        }
        $this->assertSame('9007199254740993.01', Money::fromMinor('900719925474099301', 'USD')->decimal());
        $this->assertSame('0', Money::fromDecimal('-0.00', 'USD')->amountMinor);
        $this->assertSame('1000', Money::fromDecimal('1', 'KWD')->amountMinor);
    }

    public function test_invalid_precision_unknown_currency_and_noncanonical_minor_values_are_rejected(): void
    {
        foreach ([['1.1', 'JPY'], ['1.001', 'BRL'], ['1.0001', 'KWD'], ['1e3', 'USD'], ['NaN', 'USD'], ['1', 'ZZZ'], ['1', 'usd'], ['01.00', 'USD']] as [$amount, $currency]) {
            try {
                Money::fromDecimal($amount, $currency);
                $this->fail('Invalid decimal accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['-0', '01', '1.0', '+1', '1e3', str_repeat('9', 31)] as $minor) {
            try {
                Money::fromMinor($minor, 'USD');
                $this->fail('Invalid minor amount accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
