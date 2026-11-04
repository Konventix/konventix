<?php

declare(strict_types=1);

namespace Konventix\Platform\Media;

use GdImage;
use Illuminate\Contracts\Filesystem\Filesystem;

/**
 * Generates the library's variants (ADR-0035 "generated variants") with
 * bare GD — deliberately no imaging dependency for a 480px thumbnail, one
 * cover-cropped strip and a responsive width set. Non-raster uploads (SVG,
 * PDF) simply get no variants.
 *
 * Every variant is webp and cut from one decode of the original:
 *
 * - `thumb`: the original scaled to 480px wide, for pickers and previews.
 *   Skipped when the original is no wider than that.
 * - `ticket_banner`: the original cover-cropped to the ticket PDF's banner
 *   band (`admission::tickets.document` — the full 210mm page width by
 *   22mm) at up to 1240px wide. dompdf inlines every picture as a base64
 *   `data:` URI and crops with `background-size: cover` at render time, so
 *   without this strip every ticket page carried the whole original and
 *   threw most of it away. Never upscaled: a smaller original gets the
 *   largest band-shaped box that fits inside it, and one too small for
 *   even a one-pixel strip gets none — the renderer falls back to the
 *   original in that case, exactly as it does for a row uploaded before
 *   this variant existed.
 * - `w640`, `w1280`, `w1920` (#653 AP2): the original scaled to that width,
 *   aspect kept, for `srcset` (`MediaLibrary::srcsetFor()`). A hero served
 *   at original size was 1.8 MB on a phone; the browser now picks the
 *   smallest candidate that covers its slot. Each is skipped when the
 *   original is narrower than the width — never upscaled — so a small
 *   picture simply carries fewer candidates (or none, and renders from the
 *   original). Together with `thumb` (480) they are `SRCSET_WIDTHS`.
 *
 * Memory: GD holds a decoded image as 4 bytes a pixel, so a 24-megapixel
 * camera original is about 100 MB before the first resample. `generate()`
 * measures the header first and returns no variants for a picture that would
 * not fit the memory limit, rather than letting the decode kill the worker
 * (a fatal PHP cannot catch); the original keeps being served as before.
 */
class ThumbnailGenerator
{
    private const int THUMB_WIDTH = 480;

    /** The 210mm band at 150 DPI, the ticket document's own (`TicketDocumentRenderer::DPI`). */
    public const int TICKET_BANNER_WIDTH = 1240;

    /**
     * The ticket's banner band in millimetres: the A4 page width (the band
     * is absolutely positioned across the whole page under `@page { margin:
     * 0 }`) by the band's own height. Both read off the Blade template —
     * change them together.
     */
    public const int TICKET_BANNER_BAND_WIDTH_MM = 210;

    public const int TICKET_BANNER_BAND_HEIGHT_MM = 22;

    /**
     * Every variant this generator knows how to cut, in the order it cuts
     * them. The backfill command (`media:regenerate-variants`) validates
     * `--only` against this list, so a new variant becomes backfillable by
     * being added here and nowhere else.
     *
     * @var list<string>
     */
    public const array VARIANTS = ['thumb', 'ticket_banner', 'w640', 'w1280', 'w1920'];

    /**
     * The width-bound variants `srcset` is built from: variant name => its
     * width in pixels. `thumb` is a member by being 480px wide.
     *
     * @var array<string, int>
     */
    public const array SRCSET_WIDTHS = ['thumb' => self::THUMB_WIDTH, 'w640' => 640, 'w1280' => 1280, 'w1920' => 1920];

    /** Bytes GD needs per decoded pixel (truecolor + alpha), plus headroom for the resampled copy. */
    private const int BYTES_PER_PIXEL = 5;

    /** The mime types a variant can be cut from at all. */
    public const array RASTER_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /**
     * Takes a resolved filesystem rather than a disk name: media may live on
     * a brand's own bucket, which only `DiskResolver` knows how to build
     * (ADR-0043 point 6).
     *
     * `$only` narrows the run to the named variants — what the backfill
     * command passes so an item that already carries a `thumb` is not
     * re-encoded just to gain a `ticket_banner`. Null means "all of them",
     * which is what the upload path wants.
     *
     * @param  list<string>|null  $only
     * @return array<string, string> variant name => storage path
     */
    public function generate(Filesystem $disk, string $path, string $mimeType, ?array $only = null): array
    {
        $wanted = $only === null ? self::VARIANTS : array_values(array_intersect(self::VARIANTS, $only));

        if ($wanted === [] || ! in_array($mimeType, self::RASTER_MIMES, true)) {
            return [];
        }

        $bytes = (string) $disk->get($path);

        if (! $this->fitsInMemory($bytes)) {
            return [];
        }

        $source = imagecreatefromstring($bytes);
        unset($bytes);

        if ($source === false) {
            return [];
        }

        $variants = [];

        foreach ($wanted as $name) {
            $image = match ($name) {
                'thumb' => $this->thumb($source),
                'ticket_banner' => $this->ticketBanner($source),
                default => $this->width($source, self::SRCSET_WIDTHS[$name]),
            };

            if ($image === null) {
                continue;
            }

            $variantPath = self::variantPath($path, $name);
            $disk->put($variantPath, $this->webp($image));
            $variants[$name] = $variantPath;
        }

        imagedestroy($source);

        return $variants;
    }

    /**
     * Whether decoding these bytes stays inside PHP's memory limit. An
     * unreadable header answers true: the decode then fails softly and
     * `generate()` returns no variants as it always did.
     */
    private function fitsInMemory(string $bytes): bool
    {
        $limit = $this->memoryLimit();
        $size = @getimagesizefromstring($bytes);

        if ($limit === null || $size === false) {
            return true;
        }

        return $limit > $size[0] * $size[1] * self::BYTES_PER_PIXEL + memory_get_usage() + strlen($bytes);
    }

    /** Null for no limit. */
    private function memoryLimit(): ?int
    {
        $raw = trim((string) ini_get('memory_limit'));

        if ($raw === '' || $raw === '-1') {
            return null;
        }

        $number = (int) $raw;

        return match (strtolower(substr($raw, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private function thumb(GdImage $source): ?GdImage
    {
        return $this->width($source, self::THUMB_WIDTH, allowEqual: false);
    }

    /**
     * The original scaled to `$targetWidth`, aspect kept; null when the
     * original is narrower (never upscaled). `thumb` keeps its historical
     * "no wider than" rule; a responsive width is also cut from an original
     * of exactly that width, which re-encodes it to webp for fewer bytes.
     */
    private function width(GdImage $source, int $targetWidth, bool $allowEqual = true): ?GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);

        if ($allowEqual ? $width < $targetWidth : $width <= $targetWidth) {
            return null;
        }

        $targetHeight = max(1, (int) round($height * ($targetWidth / $width)));

        return $this->resample($source, max(1, $targetWidth), $targetHeight, 0, 0, $width, $height);
    }

    /**
     * The same crop `background-size: cover; background-position: center`
     * makes: scale the original until it fills the band in both directions,
     * then keep the centred window that lands inside it.
     */
    private function ticketBanner(GdImage $source): ?GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $ratio = self::TICKET_BANNER_BAND_WIDTH_MM / self::TICKET_BANNER_BAND_HEIGHT_MM;

        // The largest band-shaped box that fits inside the original, capped
        // at the target width — so nothing is ever upscaled.
        $targetWidth = (int) min(self::TICKET_BANNER_WIDTH, $width, floor($height * $ratio));
        $targetHeight = (int) round($targetWidth / $ratio);

        if ($targetWidth < 1 || $targetHeight < 1) {
            return null;
        }

        $scale = max($targetWidth / $width, $targetHeight / $height);
        $cropWidth = min($width, (int) round($targetWidth / $scale));
        $cropHeight = min($height, (int) round($targetHeight / $scale));

        return $this->resample(
            $source,
            $targetWidth,
            $targetHeight,
            intdiv($width - $cropWidth, 2),
            intdiv($height - $cropHeight, 2),
            $cropWidth,
            $cropHeight,
        );
    }

    /**
     * @param  positive-int  $width
     * @param  positive-int  $height
     */
    private function resample(GdImage $source, int $width, int $height, int $sourceX, int $sourceY, int $sourceWidth, int $sourceHeight): GdImage
    {
        $target = imagecreatetruecolor($width, $height);
        // Keep PNG/GIF/WebP transparency instead of a black matte.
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

    private static function variantPath(string $path, string $variant): string
    {
        return preg_replace('/(\.[^.\/]+)?$/', '', $path, 1).'.'.$variant.'.webp';
    }
}
