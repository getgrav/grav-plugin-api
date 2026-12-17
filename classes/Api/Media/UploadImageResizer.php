<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Media;

use Grav\Common\Page\Medium\ImageFile;
use Grav\Common\Utils;
use Gregwar\Image\Adapter\Imagick;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Optional cap on the long edge of an uploaded raster image (api#42).
 *
 * Runs once the upload is stored, so it covers page, site and Flex object
 * media from the one place they all pass through. JPEG, PNG, WebP and AVIF are
 * scaled down in place; GIF and animated images never are, since both image
 * adapters keep only one frame. The Exif orientation is applied first, so the
 * cap lands on the long edge of the upright image.
 *
 * Nothing here can fail an upload: the file already passed every check and is
 * on disk. Whatever goes wrong, the original stays and the reason is logged.
 * The original also stays when the resized file comes out larger.
 */
final class UploadImageResizer
{
    public const RESIZED = 'resized';     // replaced by the capped copy
    public const UNCHANGED = 'unchanged'; // not an image this applies to, or already small enough
    public const SKIPPED = 'skipped';     // would not fit in memory_limit, or too costly to decode
    public const LARGER = 'larger';       // the capped copy came out larger, so the original stays
    public const FAILED = 'failed';       // anything went wrong; the original stays

    /** Bytes of memory_limit kept free besides the canvases, as core does. */
    private const MEMORY_MARGIN = 8_388_608;

    public function __construct(
        private readonly int $maxEdge,
        private readonly int $quality = 85,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * The resizer the plugin's `upload_resize` settings ask for, or null while it is off.
     */
    public static function fromConfig(object $config, ?LoggerInterface $logger = null): ?self
    {
        if (!$config->get('plugins.api.upload_resize.enabled', false)) {
            return null;
        }

        $maxEdge = (int) $config->get('plugins.api.upload_resize.max_edge', 2560);
        $quality = (int) $config->get('plugins.api.upload_resize.quality', 85);

        return $maxEdge > 0 ? new self($maxEdge, max(1, min(100, $quality)), $logger) : null;
    }

    /**
     * Cap the image at $path in place. Returns one of the class constants.
     */
    public function resize(string $path): string
    {
        $temporary = null;

        try {
            $type = self::detectType($path);
            if ($type === null || self::isAnimated($path, $type)) {
                return self::UNCHANGED;
            }

            $size = self::dimensions($path);
            if ($size === null || max($size) <= $this->maxEdge) {
                return self::UNCHANGED;
            }

            $image = new ImageFile($path);
            if (!self::adapterSupports($image->getAdapter(), $type)) {
                return self::UNCHANGED;
            }

            $reason = $this->tooCostly($image, $path, $type, $size);
            if ($reason !== null) {
                $this->log("Upload image resize skipped, the original was kept: {$reason}: {$path}");

                return self::SKIPPED;
            }

            // Upright first. Orientations 5-8 turn the image a quarter, which
            // swaps the axes, so the long edge is picked after that. Only that
            // axis is given: a resize to a box pads the image out to the box.
            $orientation = $type === 'jpeg' ? self::orientation($path) : null;
            if ($orientation !== null && $orientation > 1 && $orientation <= 8) {
                $image->applyExifOrientation($orientation);
            }
            [$width, $height] = $orientation !== null && $orientation >= 5 && $orientation <= 8 ? [$size[1], $size[0]] : $size;
            $width >= $height ? $image->resize($this->maxEdge, null) : $image->resize(null, $this->maxEdge);

            $temporary = dirname($path) . '/.' . basename($path) . '.' . bin2hex(random_bytes(4)) . '.resize';
            $image->init();
            $image->applyOperations();
            $adapter = $image->getAdapter();
            if ($adapter instanceof Imagick) {
                // ImageMagick writes the Exif block back, Orientation included,
                // and the pixels are upright now.
                $adapter->getResource()->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
            }
            match ($type) {
                'jpeg' => $adapter->saveJpeg($temporary, $this->quality),
                'png' => $adapter->savePng($temporary),
                'webp' => $adapter->saveWebp($temporary, $this->quality),
                'avif' => $adapter->saveAvif($temporary, $this->quality),
            };
            $adapter->deinit();

            clearstatcache(true, $temporary);
            $written = @getimagesize($temporary);
            if (!is_file($temporary) || !$written || max($written[0], $written[1]) > $this->maxEdge) {
                throw new RuntimeException('the image library wrote no usable image');
            }

            $original = (int) filesize($path);
            if ((int) filesize($temporary) >= $original) {
                return self::LARGER;
            }

            $mode = fileperms($path) & 0777;
            if (!@rename($temporary, $path)) {
                throw new RuntimeException('the resized copy could not replace the original');
            }
            $temporary = null;
            @chmod($path, $mode);

            return self::RESIZED;
        } catch (Throwable $e) {
            $this->log("Upload image resize failed, the original was kept: {$e->getMessage()}: {$path}");

            return self::FAILED;
        } finally {
            if ($temporary !== null) {
                @unlink($temporary);
            }
        }
    }

    /**
     * jpeg, png, webp or avif read from the file's own bytes, null for anything else.
     */
    private static function detectType(string $path): ?string
    {
        $head = (string) @file_get_contents($path, false, null, 0, 16);

        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => 'jpeg',
            str_starts_with($head, "\x89PNG\r\n\x1a\n") => 'png',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'webp',
            preg_match('/avi[fs]/', self::avifBrands($path)) === 1 => 'avif',
            default => null,
        };
    }

    /**
     * The brands in an ISO media file's ftyp box, empty for any other file.
     */
    private static function avifBrands(string $path): string
    {
        $head = (string) @file_get_contents($path, false, null, 0, 64);
        if (strlen($head) < 16 || substr($head, 4, 4) !== 'ftyp') {
            return '';
        }
        $box = min(strlen($head), unpack('N', $head)[1]);

        // The major brand, then the minor version, then the compatible brands.
        return substr($head, 8, 4) . substr($head, 16, max(0, $box - 16));
    }

    /**
     * An animated WebP (VP8X animation flag, ANIM or ANMF chunk), an APNG
     * (acTL ahead of the image data) or an AVIF image sequence (avis brand).
     */
    private static function isAnimated(string $path, string $type): bool
    {
        if ($type === 'avif') {
            return str_contains(self::avifBrands($path), 'avis');
        }
        if ($type === 'jpeg') {
            return false;
        }

        $handle = @fopen($path, 'rb');
        if (!$handle) {
            return false;
        }

        try {
            // WebP chunks: FourCC, then a little-endian size, padded to even.
            // PNG chunks: a big-endian length, then the type, then a CRC.
            $offset = $type === 'webp' ? 12 : 8;
            for ($i = 0; $i < 1000 && fseek($handle, $offset) === 0; $i++) {
                $header = (string) fread($handle, 8);
                if (strlen($header) < 8) {
                    return false;
                }
                if ($type === 'webp') {
                    $fourcc = substr($header, 0, 4);
                    $length = unpack('V', $header, 4)[1];
                    if ($fourcc === 'ANIM' || $fourcc === 'ANMF') {
                        return true;
                    }
                    if ($fourcc === 'VP8X' && (ord((string) fread($handle, 1)) & 0x02)) {
                        return true;
                    }
                    $offset += 8 + $length + ($length & 1);
                } else {
                    $length = unpack('N', $header)[1];
                    $chunk = substr($header, 4, 4);
                    if ($chunk === 'acTL') {
                        return true;
                    }
                    if ($chunk === 'IDAT' || $chunk === 'IEND') {
                        return false;
                    }
                    $offset += 12 + $length;
                }
            }

            return false;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Stored width and height, read from the header without decoding.
     *
     * @return array{0:int,1:int}|null
     */
    private static function dimensions(string $path): ?array
    {
        if (method_exists(ImageFile::class, 'decodedSize')) {
            $size = ImageFile::decodedSize($path);
            if ($size !== null) {
                return $size;
            }
        }

        $size = @getimagesize($path);

        return $size && $size[0] > 0 && $size[1] > 0 ? [(int) $size[0], (int) $size[1]] : null;
    }

    private static function adapterSupports(object $adapter, string $type): bool
    {
        if ($adapter instanceof Imagick) {
            return \Imagick::queryFormats(strtoupper($type)) !== [];
        }

        $flag = ['jpeg' => IMG_JPG, 'png' => IMG_PNG, 'webp' => IMG_WEBP, 'avif' => IMG_AVIF][$type];

        return function_exists('imagetypes')
            && (imagetypes() & $flag) !== 0
            && ($type !== 'avif' || function_exists('imageavif'));
    }

    /**
     * Why the image should not be opened at all, or null when it can be.
     *
     * GD decodes into memory_limit and running out there is a fatal error
     * nothing can catch, so the decode, a second canvas of the same size for
     * the orientation fix, and the capped canvas must fit in what is left.
     *
     * @param array{0:int,1:int} $size
     */
    private function tooCostly(ImageFile $image, string $path, string $type, array $size): ?string
    {
        if (
            $type === 'jpeg'
            && method_exists(ImageFile::class, 'jpegScanCount')
            && ImageFile::jpegScanCount($path, ImageFile::MAX_JPEG_SCANS + 1) > ImageFile::MAX_JPEG_SCANS
        ) {
            return 'more than ' . ImageFile::MAX_JPEG_SCANS . ' JPEG scans';
        }

        $left = method_exists($image, 'memoryLeft') ? $image->memoryLeft() : self::memoryLeft($image);
        if ($left === null) {
            return null;
        }

        [$width, $height] = $size;
        $scale = $this->maxEdge / max($width, $height);
        $decode = method_exists(ImageFile::class, 'decodeBytes') ? ImageFile::decodeBytes($path) : null;
        $needed = ($decode ?? 8 * $width * $height) + 4 * (int) ceil($width * $scale) * (int) ceil($height * $scale);

        return $needed > $left
            ? sprintf('about %d MB needed, %d MB left in memory_limit', $needed >> 20, max(0, $left) >> 20)
            : null;
    }

    /**
     * What is left of memory_limit for PHP's bundled GD, on a core without
     * ImageFile::memoryLeft(). Imagick and a system libgd allocate outside it.
     */
    private static function memoryLeft(ImageFile $image): ?int
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($image->getAdapter() instanceof Imagick || !(defined('GD_BUNDLED') && GD_BUNDLED) || (int) $limit <= 0) {
            return null;
        }

        return Utils::parseSize($limit) - memory_get_usage(true) - self::MEMORY_MARGIN;
    }

    /**
     * The Exif orientation of a JPEG, read the way core does when it can.
     */
    private static function orientation(string $path): ?int
    {
        if (method_exists(ImageFile::class, 'exifOrientation')) {
            return ImageFile::exifOrientation($path);
        }
        if (!function_exists('exif_read_data')) {
            return null;
        }
        $exif = @exif_read_data($path);

        return is_array($exif) && isset($exif['Orientation']) ? (int) $exif['Orientation'] : null;
    }

    private function log(string $message): void
    {
        $this->logger?->warning($message);
    }
}
