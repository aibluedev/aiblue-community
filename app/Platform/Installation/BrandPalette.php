<?php

namespace App\Platform\Installation;

use InvalidArgumentException;

/** Plain semantic CSS values only; no operator-authored CSS or executable template. */
final class BrandPalette
{
    /** @return array{light:array<string,string>,dark:array<string,string>} */
    public static function compile(string $primary, string $accent): array
    {
        foreach ([$primary, $accent] as $hex) {
            if (! preg_match('/\A#[0-9a-fA-F]{6}\z/', $hex)) {
                throw new InvalidArgumentException('invalid_brand_color');
            }
        }
        $foreground = self::contrast($primary, '#ffffff') >= self::contrast($primary, '#000000') ? '#ffffff' : '#000000';
        $result = [];
        foreach (['light' => '#ffffff', 'dark' => '#212121'] as $mode => $background) {
            $brand = $accent;
            $towards = $mode === 'light' ? '#000000' : '#ffffff';
            for ($i = 0; $i <= 100; $i++) {
                $brand = self::mix($accent, $towards, $i / 100);
                if (self::contrast($brand, $background) >= 4.5) {
                    break;
                }
            }
            $result[$mode] = ['primary' => strtolower($primary), 'primary-foreground' => $foreground, 'brand' => $brand, 'brand-subtle' => self::mix($accent, $background, 0.9), 'ring' => $brand];
        }

        return $result;
    }

    public static function contrast(string $a, string $b): float
    {
        $x = self::luminance($a);
        $y = self::luminance($b);

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    private static function luminance(string $hex): float
    {
        $values = array_map(function ($v) {
            $c = hexdec($v) / 255;

            return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($hex, 1), 2));

        return $values[0] * 0.2126 + $values[1] * 0.7152 + $values[2] * 0.0722;
    }

    private static function mix(string $a, string $b, float $weight): string
    {
        $out = '#';
        for ($i = 1; $i <= 5; $i += 2) {
            $out .= sprintf('%02x', (int) round(hexdec(substr($a, $i, 2)) * (1 - $weight) + hexdec(substr($b, $i, 2)) * $weight));
        }

        return $out;
    }
}
