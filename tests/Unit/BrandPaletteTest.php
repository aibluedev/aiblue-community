<?php

namespace Tests\Unit;

use App\Platform\Installation\BrandPalette;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BrandPaletteTest extends TestCase
{
    public function test_semantic_palette_has_readable_button_and_accent_contrast_in_both_themes(): void
    {
        foreach (['#ffffff', '#000000', '#ffdddd', '#ff0000', '#ffff00', '#123456', '#888888'] as $color) {
            $palette = BrandPalette::compile($color, $color);
            foreach (['light' => '#ffffff', 'dark' => '#212121'] as $theme => $background) {
                $this->assertGreaterThanOrEqual(4.5, BrandPalette::contrast($palette[$theme]['primary'], $palette[$theme]['primary-foreground']));
                $this->assertGreaterThanOrEqual(4.5, BrandPalette::contrast($palette[$theme]['brand'], $background));
                foreach ($palette[$theme] as $value) {
                    $this->assertMatchesRegularExpression('/\A#[a-f0-9]{6}\z/', $value);
                }
            }
        }
    }

    public function test_arbitrary_css_is_not_a_theme_value(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BrandPalette::compile('red;--foo:bar', '#ffffff');
    }
}
