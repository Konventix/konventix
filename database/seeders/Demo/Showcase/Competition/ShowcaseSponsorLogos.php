<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Competition;

use GdImage;
use Illuminate\Http\UploadedFile;
use Konventix\Platform\Media\StoreMediaUpload;
use Konventix\Platform\Models\MediaItem;

/**
 * Sponsor logos the media library does not have yet (STORY.md "Sponsors:
 * four, one inactive, with logos (light and dark)"). `DemoMediaSeeder`
 * uploads light logos for Hexatech and Northwind only; the others and every
 * dark variant are drawn here — a landscape placeholder with the sponsor's
 * name, bare GD like `DemoMediaSeeder` — and pushed through Platform's real
 * `StoreMediaUpload`, so each one is stored, gets its `thumb` and can be
 * measured by Sponsoring's landscape check (D-SPO-02).
 *
 * A light logo is the sponsor's colour on a pale ground, a dark one pale
 * text on the colour, for the dark theme. Idempotent per file name: an
 * existing upload is found and reused, never uploaded twice. Run inside the
 * brand (the media library is brand-scoped, ADR-0010).
 */
final class ShowcaseSponsorLogos
{
    private const int WIDTH = 720;

    private const int HEIGHT = 360;

    public function __construct(private readonly StoreMediaUpload $store) {}

    /**
     * @param  array{int, int, int}  $colour  the sponsor's colour
     */
    public function logo(string $brandId, string $slug, string $label, array $colour, bool $dark): MediaItem
    {
        $filename = sprintf('showcase-sponsor-%s%s.png', $slug, $dark ? '-dark' : '');
        $existing = MediaItem::query()->firstWhere('original_filename', $filename);

        if ($existing !== null) {
            return $existing;
        }

        $upload = $this->draw($filename, $label, $colour, $dark);

        try {
            return $this->store->handle(
                brandId: $brandId,
                file: $upload,
                altText: $dark ? "{$label} Logo (dunkel)" : "{$label} Logo",
                uploadedByUserId: null,
            );
        } finally {
            @unlink($upload->getPathname());
        }
    }

    /**
     * @param  array{int, int, int}  $colour
     */
    private function draw(string $filename, string $label, array $colour, bool $dark): UploadedFile
    {
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        [$red, $green, $blue] = $colour;

        $ground = $dark ? [$red, $green, $blue] : [246, 246, 244];
        $ink = $dark ? [250, 250, 250] : [$red, $green, $blue];

        imagefilledrectangle($image, 0, 0, self::WIDTH, self::HEIGHT, $this->allocate($image, ...$ground));
        $this->stamp($image, mb_strtoupper(mb_substr($label, 0, 16)), $ground, $ink);

        $path = (string) tempnam(sys_get_temp_dir(), 'konventix-sponsor-');
        imagepng($image, $path);

        // `test: true` skips is_uploaded_file(): the file comes from this
        // process, not from a POST (as in DemoMediaSeeder).
        return new UploadedFile($path, $filename, test: true);
    }

    /**
     * The label drawn once in GD's largest built-in font and scaled up into
     * the middle of the image: readable type without a font file to ship.
     *
     * @param  array{int, int, int}  $ground
     * @param  array{int, int, int}  $ink
     */
    private function stamp(GdImage $image, string $label, array $ground, array $ink): void
    {
        $textWidth = max(1, imagefontwidth(5) * strlen($label));
        $textHeight = max(1, imagefontheight(5));

        $canvas = imagecreatetruecolor($textWidth, $textHeight);
        imagefilledrectangle($canvas, 0, 0, $textWidth, $textHeight, $this->allocate($canvas, ...$ground));
        imagestring($canvas, 5, 0, 0, $label, $this->allocate($canvas, ...$ink));

        $scale = max(2, (int) floor((self::WIDTH * 0.75) / $textWidth));
        $scaledWidth = $textWidth * $scale;
        $scaledHeight = $textHeight * $scale;

        imagecopyresampled(
            $image,
            $canvas,
            (int) ((self::WIDTH - $scaledWidth) / 2),
            (int) ((self::HEIGHT - $scaledHeight) / 2),
            0,
            0,
            $scaledWidth,
            $scaledHeight,
            $textWidth,
            $textHeight,
        );
    }

    private function allocate(GdImage $image, int $red, int $green, int $blue): int
    {
        $colour = imagecolorallocate($image, max(0, min(255, $red)), max(0, min(255, $green)), max(0, min(255, $blue)));

        return $colour === false ? 0 : $colour;
    }
}
