<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Tests\Unit\Media;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\Page\Medium\ImageFile;
use Grav\Plugin\Api\Controllers\MediaController;
use Grav\Plugin\Api\Media\UploadImageResizer;
use Grav\Plugin\Api\Tests\Unit\TestHelper;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use ReflectionMethod;

/**
 * The optional cap on the long edge of uploaded images (api#42). Fixtures are
 * drawn with GD in each test, small enough that a low cap stands in for 2560.
 */
#[CoversClass(UploadImageResizer::class)]
#[RequiresPhpExtension('gd')]
final class UploadImageResizerTest extends TestCase
{
    private string $dir;
    private ResizerTestLogger $logger;
    private Grav $grav;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/grav_api_upload_resize_' . uniqid();
        mkdir($this->dir, 0775, true);
        $this->logger = new ResizerTestLogger();
        $this->installGrav([]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->dir);
    }

    #[Test]
    public function an_oversize_jpeg_is_capped_on_its_long_edge(): void
    {
        $path = $this->dir . '/photo.jpg';
        $this->writeJpeg($path, 800, 600, 90);
        $before = filesize($path);

        $result = $this->resizer(400)->resize($path);

        self::assertSame(UploadImageResizer::RESIZED, $result);
        self::assertSame([400, 300], $this->dimensions($path));
        clearstatcache();
        self::assertLessThan($before, filesize($path));
        self::assertSame([], $this->logger->messages);
        self::assertSame(['photo.jpg'], $this->filesInDir(), 'no temporary file is left behind');
    }

    public static function stillFormats(): array
    {
        return ['png' => ['png', IMG_PNG], 'webp' => ['webp', IMG_WEBP], 'avif' => ['avif', IMG_AVIF]];
    }

    #[Test]
    #[DataProvider('stillFormats')]
    public function oversize_png_webp_and_avif_are_capped_in_their_own_format(string $format, int $flag): void
    {
        if (!(imagetypes() & $flag) || !function_exists('image' . $format)) {
            self::markTestSkipped("GD was built without {$format}.");
        }

        $image = imagecreatetruecolor(600, 800);
        imagefilledrectangle($image, 0, 0, 599, 799, imagecolorallocate($image, 30, 120, 200));
        $path = $this->dir . '/still.' . $format;
        ('image' . $format)($image, $path);
        $mime = getimagesize($path)['mime'];

        self::assertSame(UploadImageResizer::RESIZED, $this->resizer(400)->resize($path));
        self::assertSame([300, 400], $this->dimensions($path));
        self::assertSame($mime, getimagesize($path)['mime']);
    }

    #[Test]
    public function an_image_that_would_not_fit_in_memory_limit_is_not_opened(): void
    {
        if (!property_exists(ImageFile::class, 'gdUsesMemoryLimit')) {
            self::markTestSkipped('Needs Grav 2.2.35 or newer.');
        }

        $path = $this->dir . '/huge.jpg';
        $this->writeJpeg($path, 3000, 2000, 50);
        $bytes = file_get_contents($path);

        // Count GD's canvases against memory_limit, as PHP's bundled GD does,
        // and leave about 16 MB: two 3000x2000 canvases take 48 MB.
        $bundled = new \ReflectionProperty(ImageFile::class, 'gdUsesMemoryLimit');
        $previousLimit = ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 24 * 1048576));
        $bundled->setValue(null, true);
        try {
            $result = $this->resizer(400)->resize($path);
        } finally {
            $bundled->setValue(null, null);
            ini_set('memory_limit', (string) $previousLimit);
        }

        self::assertSame(UploadImageResizer::SKIPPED, $result);
        self::assertSame($bytes, file_get_contents($path));
        self::assertCount(1, $this->logger->messages);
        self::assertStringContainsString('memory_limit', $this->logger->messages[0]);
    }

    #[Test]
    public function an_image_within_the_cap_is_left_alone(): void
    {
        $path = $this->dir . '/small.jpg';
        $this->writeJpeg($path, 400, 300, 90);
        $bytes = file_get_contents($path);

        self::assertSame(UploadImageResizer::UNCHANGED, $this->resizer(400)->resize($path));
        self::assertSame($bytes, file_get_contents($path));
    }

    #[Test]
    #[RequiresPhpExtension('exif')]
    public function an_exif_rotated_portrait_is_capped_on_its_upright_long_edge(): void
    {
        // Stored as an 800x600 landscape with Orientation 6 (turn 90 degrees
        // clockwise to view), so the upright photo is a 600x800 portrait. The
        // stored left half is red and the right half blue, which upright puts
        // red on top and blue at the bottom.
        $image = imagecreatetruecolor(800, 600);
        imagefilledrectangle($image, 0, 0, 399, 599, imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, 400, 0, 799, 599, imagecolorallocate($image, 0, 0, 255));
        $path = $this->dir . '/portrait.jpg';
        imagejpeg($image, $path, 90);
        file_put_contents($path, self::withExifOrientation((string) file_get_contents($path), 6));

        $result = $this->resizer(400)->resize($path);

        self::assertSame(UploadImageResizer::RESIZED, $result);
        self::assertSame([300, 400], $this->dimensions($path));
        $resized = imagecreatefromjpeg($path);
        self::assertSame('red', self::colorName($resized, 150, 20));
        self::assertSame('blue', self::colorName($resized, 150, 380));
    }

    #[Test]
    public function a_gif_is_never_touched(): void
    {
        $image = imagecreate(800, 600);
        imagecolorallocate($image, 10, 200, 30);
        $path = $this->dir . '/banner.gif';
        imagegif($image, $path);
        $bytes = file_get_contents($path);

        self::assertSame(UploadImageResizer::UNCHANGED, $this->resizer(400)->resize($path));
        self::assertSame($bytes, file_get_contents($path));
        self::assertSame([], $this->logger->messages);
    }

    #[Test]
    public function an_animated_webp_is_never_touched(): void
    {
        if (!(imagetypes() & IMG_WEBP)) {
            self::markTestSkipped('GD was built without WebP.');
        }

        $path = $this->dir . '/loop.webp';
        file_put_contents($path, $this->animatedWebp(800, 600));
        $bytes = file_get_contents($path);
        self::assertSame([800, 600], $this->dimensions($path), 'the fixture reads as an oversize WebP');

        self::assertSame(UploadImageResizer::UNCHANGED, $this->resizer(400)->resize($path));
        self::assertSame($bytes, file_get_contents($path));
        self::assertSame([], $this->logger->messages);
    }

    #[Test]
    public function a_resized_copy_larger_than_the_original_is_discarded(): void
    {
        // Noise saved at quality 5 is small; the same noise at quality 100,
        // barely scaled down, is several times larger.
        $path = $this->dir . '/noise.jpg';
        $image = imagecreatetruecolor(800, 600);
        mt_srand(42);
        for ($y = 0; $y < 600; $y++) {
            for ($x = 0; $x < 800; $x++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        imagejpeg($image, $path, 5);
        $bytes = file_get_contents($path);

        $result = (new UploadImageResizer(760, 100, $this->logger))->resize($path);

        self::assertSame(UploadImageResizer::LARGER, $result);
        self::assertSame($bytes, file_get_contents($path));
        self::assertSame(['noise.jpg'], $this->filesInDir(), 'the discarded copy is removed');
    }

    #[Test]
    public function a_failed_resize_keeps_the_original_and_logs_it(): void
    {
        // A JPEG whose header declares 800x600 but which holds no image data:
        // it measures as oversize and the decoder then gives up.
        $sof = "\xFF\xC0" . pack('n', 17) . "\x08" . pack('nn', 600, 800) . "\x03"
            . "\x01\x22\x00" . "\x02\x11\x01" . "\x03\x11\x01";
        $bytes = "\xFF\xD8" . $sof . str_repeat("\x00", 64) . "\xFF\xD9";
        $path = $this->dir . '/broken.jpg';
        file_put_contents($path, $bytes);
        self::assertSame([800, 600], $this->dimensions($path), 'the fixture measures as oversize');

        $result = $this->resizer(400)->resize($path);

        self::assertSame(UploadImageResizer::FAILED, $result);
        self::assertSame($bytes, file_get_contents($path));
        self::assertCount(1, $this->logger->messages);
        self::assertStringContainsString('the original was kept', $this->logger->messages[0]);
        self::assertSame(['broken.jpg'], $this->filesInDir());
    }

    #[Test]
    public function the_setting_is_off_unless_enabled(): void
    {
        self::assertNull(UploadImageResizer::fromConfig(new Config([])));
        self::assertNull(UploadImageResizer::fromConfig(new Config(['plugins' => ['api' => ['upload_resize' => ['enabled' => false, 'max_edge' => 400]]]])));
        self::assertInstanceOf(UploadImageResizer::class, UploadImageResizer::fromConfig(new Config(['plugins' => ['api' => ['upload_resize' => ['enabled' => true]]]])));
    }

    #[Test]
    public function an_upload_is_untouched_while_the_setting_is_off(): void
    {
        $name = $this->upload(['enabled' => false, 'max_edge' => 400], 'off.jpg');

        self::assertSame([800, 600], $this->dimensions($this->dir . '/' . $name));
    }

    #[Test]
    public function an_upload_is_capped_once_stored_while_the_setting_is_on(): void
    {
        $name = $this->upload(['enabled' => true, 'max_edge' => 400], 'on.jpg');

        self::assertSame([400, 300], $this->dimensions($this->dir . '/' . $name));
    }

    private function resizer(int $maxEdge): UploadImageResizer
    {
        return new UploadImageResizer($maxEdge, 85, $this->logger);
    }

    /** Run an 800x600 JPEG through the real upload pipeline (HandlesMediaUploads). */
    private function upload(array $settings, string $filename): string
    {
        $source = $this->dir . '/source.tmp';
        $this->writeJpeg($source, 800, 600, 90);
        $data = (string) file_get_contents($source);
        unlink($source);

        $config = $this->installGrav(['security' => ['uploads_dangerous_extensions' => ['php']], 'plugins' => ['api' => ['upload_resize' => $settings]]]);
        $controller = new MediaController($this->grav, $config);
        $file = new UploadedFile(Stream::create($data), strlen($data), UPLOAD_ERR_OK, $filename, 'image/jpeg');

        $method = new ReflectionMethod($controller, 'processUploadedFile');

        return $method->invoke($controller, $file, $this->dir);
    }

    private function installGrav(array $config): Config
    {
        $config = new Config($config + ['system' => ['images' => ['adapter' => 'gd']]]);
        $this->grav = TestHelper::createMockGrav(['config' => $config, 'log' => $this->logger]);

        return $config;
    }

    private function writeJpeg(string $path, int $width, int $height, int $quality): void
    {
        $image = imagecreatetruecolor($width, $height);
        for ($x = 0; $x < $width; $x += 8) {
            imagefilledrectangle($image, $x, 0, $x + 7, $height - 1, imagecolorallocate($image, $x % 256, 128, 255 - $x % 256));
        }
        imagejpeg($image, $path, $quality);
    }

    /** @return array{0:int,1:int} */
    private function dimensions(string $path): array
    {
        clearstatcache();
        $size = getimagesize($path);

        return [$size[0], $size[1]];
    }

    /** @return string[] */
    private function filesInDir(): array
    {
        return array_values(array_diff(scandir($this->dir) ?: [], ['.', '..']));
    }

    /** Insert an APP1 Exif segment holding only an Orientation tag right after SOI. */
    private static function withExifOrientation(string $jpeg, int $orientation): string
    {
        $tiff = 'MM' . pack('nN', 42, 8) . pack('n', 1) . pack('nnN', 0x0112, 3, 1) . pack('nn', $orientation, 0) . pack('N', 0);
        $payload = "Exif\0\0" . $tiff;

        return "\xFF\xD8" . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }

    private static function colorName(\GdImage $image, int $x, int $y): string
    {
        $rgb = imagecolorat($image, $x, $y);
        [$r, $b] = [($rgb >> 16) & 0xFF, $rgb & 0xFF];

        return $r > 200 && $b < 60 ? 'red' : ($b > 200 && $r < 60 ? 'blue' : sprintf('#%06x', $rgb));
    }

    /**
     * An animated WebP: VP8X with the animation flag, an ANIM chunk and one
     * ANMF frame wrapping a still GD encoded.
     */
    private function animatedWebp(int $width, int $height): string
    {
        $frame = imagecreatetruecolor(16, 16);
        ob_start();
        imagewebp($frame, null, 80);
        $still = (string) ob_get_clean();
        $bitstream = substr($still, 12); // the VP8 / VP8L chunk

        $u24 = static fn (int $v): string => substr(pack('V', $v), 0, 3);
        $chunk = static fn (string $fourcc, string $data): string
            => $fourcc . pack('V', strlen($data)) . $data . (strlen($data) % 2 ? "\0" : '');

        $vp8x = $chunk('VP8X', "\x02\0\0\0" . $u24($width - 1) . $u24($height - 1));
        $anim = $chunk('ANIM', "\0\0\0\0" . pack('v', 0));
        $anmf = $chunk('ANMF', $u24(0) . $u24(0) . $u24(15) . $u24(15) . $u24(100) . "\0" . $bitstream);
        $body = 'WEBP' . $vp8x . $anim . $anmf;

        return 'RIFF' . pack('V', strlen($body)) . $body;
    }
}

final class ResizerTestLogger extends AbstractLogger
{
    /** @var string[] */
    public array $messages = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->messages[] = (string) $message;
    }
}
