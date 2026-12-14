<?php

namespace App\Platform\Commerce;

use InvalidArgumentException;
use JsonSerializable;

/** Provider-independent user money, separate from provider nanocosts and credit units. No float or FX. */
final readonly class Money implements JsonSerializable
{
    private function __construct(public string $amountMinor, public string $currency, public int $minorUnit) {}

    public static function fromMinor(string $amount, string $currency): self
    {
        if (! preg_match('/\A-?(?:0|[1-9]\d{0,29})\z/', $amount) || $amount === '-0') {
            throw new InvalidArgumentException('invalid_minor_amount');
        }

        return new self($amount, $currency, Currencies::digits($currency));
    }

    /** Exact conversion only. A future calculated price must choose rounding explicitly first. */
    public static function fromDecimal(string $amount, string $currency): self
    {
        $digits = Currencies::digits($currency);
        if (! preg_match('/\A(-?)(0|[1-9]\d{0,29})(?:\.(\d+))?\z/', $amount, $parts) || strlen($parts[3] ?? '') > $digits) {
            throw new InvalidArgumentException('invalid_currency_precision');
        }
        $minor = ltrim($parts[2].str_pad($parts[3] ?? '', $digits, '0'), '0');
        $minor = $minor === '' ? '0' : ($parts[1].$minor);

        return self::fromMinor($minor, $currency);
    }

    public function decimal(): string
    {
        $negative = str_starts_with($this->amountMinor, '-');
        $absolute = ltrim($this->amountMinor, '-');
        if ($this->minorUnit === 0) {
            return $this->amountMinor;
        }
        $padded = str_pad($absolute, $this->minorUnit + 1, '0', STR_PAD_LEFT);

        return ($negative ? '-' : '').substr($padded, 0, -$this->minorUnit).'.'.substr($padded, -$this->minorUnit);
    }

    /** Exact PT/EN display with an unambiguous ISO code; never feeds a float formatter. */
    public function format(string $locale): string
    {
        if (! in_array($locale, ['pt_BR', 'en'], true)) {
            throw new InvalidArgumentException('unsupported_money_locale');
        }
        [$whole, $fraction] = array_pad(explode('.', $this->decimal(), 2), 2, null);
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', $locale === 'pt_BR' ? '.' : ',', $whole);

        return $this->currency."\u{00A0}".$whole.($fraction !== null ? ($locale === 'pt_BR' ? ',' : '.').$fraction : '');
    }

    /** @return array{schema:string,amount_minor:string,currency:string,minor_unit:int} */
    public function jsonSerialize(): array
    {
        return ['schema' => 'aiblue.money.v1', 'amount_minor' => $this->amountMinor, 'currency' => $this->currency, 'minor_unit' => $this->minorUnit];
    }
}
