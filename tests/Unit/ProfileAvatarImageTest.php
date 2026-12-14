<?php

namespace Tests\Unit;

use App\Platform\Installation\BrandingSettings;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ProfileAvatarImageTest extends TestCase
{
    /** @var list<string> */
    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        Container::setInstance(new Application(sys_get_temp_dir()));
    }

    private function upload(string $bytes, string $name = 'private-name.png', string $mime = 'image/png'): UploadedFile
    {
        $file = tempnam(sys_get_temp_dir(), 'aiblue-avatar-unit-');
        $this->temporary[] = $file;
        file_put_contents($file, $bytes);

        return new UploadedFile($file, $name, $mime, null, true);
    }

    private function raster(string $type = 'png', bool $alpha = false): string
    {
        $image = imagecreatetruecolor(80, 40);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefilledrectangle($image, 0, 0, 79, 39, imagecolorallocatealpha($image, 0, 0, 255, $alpha ? 127 : 0));
        imagefilledrectangle($image, 20, 0, 59, 39, imagecolorallocatealpha($image, 255, 0, 0, $alpha ? 127 : 0));
        ob_start();
        match ($type) {
            'png' => imagepng($image),
            'jpeg' => imagejpeg($image, null, 95),
            'webp' => imagewebp($image, null, 90),
        };
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function denied(string $bytes, string $name = 'bad.png'): void
    {
        try {
            (new BrandingSettings)->profileImage($this->upload($bytes, $name));
            $this->fail('Invalid raster accepted');
        } catch (HttpException $failure) {
            $this->assertSame(422, $failure->getStatusCode());
        }
    }

    public function test_all_supported_rasters_are_independently_square_cropped_and_reencoded(): void
    {
        foreach (['png', 'jpeg', 'webp'] as $format) {
            $original = $this->raster($format);
            $asset = (new BrandingSettings)->profileImage($this->upload($original, 'untrusted.php', 'text/plain'));
            $this->assertSame('image/webp', $asset['mime']);
            $this->assertSame(hash('sha256', $asset['bytes']), $asset['digest']);
            $this->assertSame([256, 256], array_slice(getimagesizefromstring($asset['bytes']), 0, 2));
            $this->assertLessThanOrEqual(524288, strlen($asset['bytes']));
            $decoded = imagecreatefromstring($asset['bytes']);
            $pixel = imagecolorsforindex($decoded, imagecolorat($decoded, 64, 128));
            $this->assertGreaterThan(220, $pixel['red']);
            $this->assertLessThan(40, $pixel['blue']);
            imagedestroy($decoded);
        }
    }

    public function test_original_comments_and_trailing_payload_never_survive(): void
    {
        $jpeg = $this->raster('jpeg');
        $private = 'PRIVATE-GPS-XMP-DO-NOT-RETAIN';
        $jpeg = substr($jpeg, 0, 2)."\xff\xfe".pack('n', strlen($private) + 2).$private.substr($jpeg, 2).'<?php forbidden_payload();';
        $asset = (new BrandingSettings)->profileImage($this->upload($jpeg, 'location.jpg'));
        $this->assertStringNotContainsString($private, $asset['bytes']);
        $this->assertStringNotContainsString('forbidden_payload', $asset['bytes']);
        $this->assertSame(['bytes', 'mime', 'digest'], array_keys($asset));
    }

    public function test_transparency_remains_available_without_retaining_original_file(): void
    {
        $original = $this->raster(alpha: true);
        $asset = (new BrandingSettings)->profileImage($this->upload($original));
        $decoded = imagecreatefromstring($asset['bytes']);
        $pixel = imagecolorsforindex($decoded, imagecolorat($decoded, 128, 128));
        $this->assertSame(127, $pixel['alpha']);
        $this->assertNotSame($original, $asset['bytes']);
        imagedestroy($decoded);
    }

    public function test_svg_and_html_with_image_filenames_are_rejected(): void
    {
        $this->denied('<svg xmlns="http://www.w3.org/2000/svg"><script>no()</script></svg>');
        $this->denied('<html>not an image</html>', 'picture.jpg');
    }

    public function test_gif_and_malformed_supported_headers_are_rejected(): void
    {
        $this->denied(base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'), 'animated.gif');
        $this->denied(substr($this->raster(), 0, 35));
    }

    public function test_input_byte_and_predecode_dimension_limits_are_enforced(): void
    {
        $this->denied($this->raster().str_repeat('x', 524288));
        $chunk = fn ($type, $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $bomb = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 65535, 65535, 8, 2, 0, 0, 0)).$chunk('IEND', '');
        $this->denied($bomb);
    }
}
