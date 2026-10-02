<?php

declare(strict_types=1);

namespace Konventix\Platform\Media;

use Carbon\CarbonImmutable;
use GdImage;
use Throwable;

/**
 * Gallery-grade variants with bare GD (ADR-0077, D-GAL-05): decode once,
 * turn upright by the EXIF orientation, cut each spec, encode WebP. GD
 * writes no metadata, so EXIF — GPS included — is gone from every variant
 * by construction; the capture time is read from the original first.
 *
 * HEIC is not decodable by GD (and the image ships no libheif): uploads of
 * it are refused before they get here (gallery `AcceptedGalleryImage`).
 * Never upscales.
 */
class ImageRenderer
{
    /**
     * @param  list<VariantSpec>  $specs
     * @return array<string, string>|null
     */
    public function render(string $bytes, array $specs): ?array
    {
        $source = @imagecreatefromstring($bytes);

        if ($source === false) {
            return null;
        }

        $source = $this->upright($source, (int) ($this->exif($bytes)['Orientation'] ?? 1));
        $rendered = [];

        foreach ($specs as $spec) {
            $rendered[$spec->name] = $this->webp(match ($spec->fit) {
                VariantFit::Square => $this->square($source, $spec->size),
                VariantFit::LongEdge => $this->longEdge($source, $spec->size),
            });
        }

        imagedestroy($source);

        return $rendered;
    }

    public function captureTime(string $bytes): ?CarbonImmutable
    {
        $exif = $this->exif($bytes);
        $raw = $exif['DateTimeOriginal'] ?? $exif['DateTimeDigitized'] ?? null;

        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $offset = $exif['OffsetTimeOriginal'] ?? null;

        try {
            $parsed = CarbonImmutable::createFromFormat('Y:m:d H:i:s', trim($raw, " \0"), is_string($offset) && $offset !== '' ? $offset : 'UTC');
        } catch (Throwable) {
            return null;
        }

        return $parsed instanceof CarbonImmutable ? $parsed->utc() : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function exif(string $bytes): array
    {
        // `exif` is in the image since 0.19.0; a build without it simply has no capture times.
        if (! function_exists('exif_read_data') || ! str_starts_with($bytes, "\xFF\xD8")) {
            return [];
        }

        $stream = fopen('php://memory', 'r+b');

        if ($stream === false) {
            return [];
        }

        fwrite($stream, $bytes);
        rewind($stream);
        $data = @exif_read_data($stream);
        fclose($stream);

        return is_array($data) ? $data : [];
    }

    private function upright(GdImage $image, int $orientation): GdImage
    {
        $turned = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            5, 6 => imagerotate($image, -90, 0),
            7, 8 => imagerotate($image, 90, 0),
            default => $image,
        };

        if ($turned === false) {
            return $image;
        }

        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($turned, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($turned, IMG_FLIP_VERTICAL);
        }

        return $turned;
    }

    private function square(GdImage $source, int $size): GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $side = min($width, $height);
        $target = max(1, min($size, $side));

        return $this->resample($source, $target, $target, intdiv($width - $side, 2), intdiv($height - $side, 2), $side, $side);
    }

    private function longEdge(GdImage $source, int $size): GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, $size / max($width, $height));

        return $this->resample($source, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)), 0, 0, $width, $height);
    }

    /**
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     */
    private function resample(GdImage $source, int $width, int $height, int $sourceX, int $sourceY, int $sourceWidth, int $sourceHeight): GdImage
    {
        $target = imagecreatetruecolor($width, $height);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagecopyresampled($target, $source, 0, 0, $sourceX, $sourceY, $width, $height, $sourceWidth, $sourceHeight);

        return $target;
    }

    private function webp(GdImage $image): string
    {
        ob_start();
        imagewebp($image, null, 82);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }
}
