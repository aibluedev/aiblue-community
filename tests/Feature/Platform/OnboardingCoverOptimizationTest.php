<?php

namespace App\Platform\Installation {
    /** Test-only native encoder boundary. Normal mode delegates to the actual GD implementation. */
    function imagewebp(\GdImage $image, $file = null, int $quality = -1): bool
    {
        $GLOBALS['cover_encoder_calls'] = ($GLOBALS['cover_encoder_calls'] ?? 0) + 1;
        $GLOBALS['cover_encoder_quality'] = $quality;
        if (($GLOBALS['cover_encoder_mode'] ?? null) === 'failure') {
            echo 'PRIVATE_ENCODER_DIAGNOSTIC';

            return false;
        }
        if (($GLOBALS['cover_encoder_mode'] ?? null) === 'oversize') {
            echo str_repeat('x', 524289);

            return true;
        }

        return \imagewebp($image, $file, $quality);
    }
}

namespace Tests\Feature\Platform {
    use App\Models\User;
    use App\Platform\Installation\BrandingSettings;
    use Illuminate\Foundation\Testing\DatabaseMigrations;
    use Illuminate\Http\UploadedFile;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Http;
    use Illuminate\Support\Facades\Storage;
    use Tests\TestCase;

    final class OnboardingCoverOptimizationTest extends TestCase
    {
        use DatabaseMigrations;

        protected function setUp(): void
        {
            parent::setUp();
            $this->withoutVite();
            Http::preventStrayRequests();
            Storage::fake('local');
            $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]))->withSession(['auth.password_confirmed_at' => time()]);
            DB::setDefaultConnection('pgsql');
            $GLOBALS['cover_encoder_mode'] = null;
            $GLOBALS['cover_encoder_calls'] = 0;
            if (! function_exists('imagewebp') || ! function_exists('imagecreatefromwebp')) {
                $this->markTestSkipped('Existing GD WebP encoder/decoder required; no dependency is installed by this test.');
            }
        }

        protected function tearDown(): void
        {
            unset($GLOBALS['cover_encoder_mode'], $GLOBALS['cover_encoder_calls'], $GLOBALS['cover_encoder_quality']);
            DB::setDefaultConnection('migrator');
            parent::tearDown();
        }

        private function raster(string $type, int $size = 96): string
        {
            $image = imagecreatetruecolor($size, $size);
            imagealphablending($image, false);
            imagesavealpha($image, true);
            for ($y = 0; $y < $size; $y++) {
                for ($x = 0; $x < $size; $x++) {
                    $color = imagecolorallocatealpha($image, ($x * 3) % 256, ($y * 3) % 256, ($x + $y) % 256, $x < 16 && $y < 16 ? 127 : 0);
                    imagesetpixel($image, $x, $y, $color);
                }
            }
            ob_start();
            $type === 'png' ? imagepng($image, null, 0) : imagejpeg($image, null, 100);
            $bytes = ob_get_clean();
            imagedestroy($image);

            return $bytes;
        }

        private function upload(string $bytes, string $extension): array
        {
            $this->post('/operator/installation/branding/cover', ['version' => DB::table('installation_settings')->value('version'), 'action' => 'replace', 'public_assets_confirmed' => true, 'onboarding_cover' => UploadedFile::fake()->createWithContent('fixture.'.$extension, $bytes)])->assertRedirect('/operator/installation')->assertDontSee('PRIVATE_ENCODER_DIAGNOSTIC');
            $cover = (new BrandingSettings)->public()['onboarding_cover'];
            $response = $this->get($cover['url'])->assertOk();
            $this->assertSame($cover['digest'], hash('sha256', $response->getContent()));
            $this->assertSame($cover['mime'], $response->headers->get('Content-Type'));

            return [$cover, $response->getContent()];
        }

        public function test_custom_png_and_jpeg_are_smaller_valid_webp_with_unchanged_dimensions_and_png_alpha(): void
        {
            foreach (['png', 'jpg'] as $extension) {
                $original = $this->raster($extension === 'png' ? 'png' : 'jpeg');
                $this->assertGreaterThanOrEqual(1024, strlen($original));
                [$cover, $bytes] = $this->upload($original, $extension);
                $this->assertSame('image/webp', $cover['mime']);
                $this->assertLessThan(strlen($original), strlen($bytes));
                $this->assertLessThanOrEqual(524288, strlen($bytes));
                $this->assertSame([96, 96], array_slice(getimagesizefromstring($bytes), 0, 2));
                $this->assertSame(85, $GLOBALS['cover_encoder_quality']);
                if ($extension === 'png') {
                    $decoded = imagecreatefromstring($bytes);
                    $this->assertSame(127, imagecolorsforindex($decoded, imagecolorat($decoded, 2, 2))['alpha']);
                    imagedestroy($decoded);
                }
            }
            Http::assertNothingSent();
        }

        public function test_existing_webp_and_the_owner_default_remain_byte_identical(): void
        {
            $original = file_get_contents(public_path('images/onboarding-cover.webp'));
            [$cover, $bytes] = $this->upload($original, 'webp');
            $this->assertSame($original, $bytes);
            $this->assertSame('image/webp', $cover['mime']);
            $this->assertSame('6c51ced7cecf1f8e10c9f86f40f27e13e83b696549862f48b1cb77a8abcdcfb1', hash('sha256', $bytes));
            $this->assertSame(0, $GLOBALS['cover_encoder_calls']);
            $this->assertSame('6c51ced7cecf1f8e10c9f86f40f27e13e83b696549862f48b1cb77a8abcdcfb1', hash_file('sha256', public_path('images/onboarding-cover.webp')));
            Http::assertNothingSent();
        }

        public function test_jpeg_exif_orientation_metadata_is_retained_without_conversion(): void
        {
            $original = $this->raster('jpeg');
            // Native JPEG + a minimal TIFF IFD0 Orientation=6 APP1 segment.
            $exif = "Exif\0\0II".pack('v', 42).pack('V', 8).pack('v', 1).pack('v', 0x0112).pack('v', 3).pack('V', 1).pack('v', 6)."\0\0".pack('V', 0);
            $jpeg = substr($original, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($original, 2);
            [$cover, $bytes] = $this->upload($jpeg, 'jpg');
            $this->assertSame('image/jpeg', $cover['mime']);
            $this->assertSame($jpeg, $bytes);
            $this->assertSame(0, $GLOBALS['cover_encoder_calls']);
            Http::assertNothingSent();
        }

        public function test_encoder_failure_overflow_and_tiny_no_gain_policy_preserve_the_validated_original(): void
        {
            $original = $this->raster('png');
            foreach (['failure', 'oversize'] as $mode) {
                $GLOBALS['cover_encoder_mode'] = $mode;
                [$cover, $bytes] = $this->upload($original, 'png');
                $this->assertSame('image/png', $cover['mime']);
                $this->assertSame($original, $bytes);
            }
            $GLOBALS['cover_encoder_mode'] = null;
            $GLOBALS['cover_encoder_calls'] = 0;
            $tiny = $this->raster('png', 1);
            $this->assertLessThan(1024, strlen($tiny));
            [$cover, $bytes] = $this->upload($tiny, 'png');
            $this->assertSame('image/png', $cover['mime']);
            $this->assertSame($tiny, $bytes);
            $this->assertSame(0, $GLOBALS['cover_encoder_calls']);
            Http::assertNothingSent();
        }
    }
}
