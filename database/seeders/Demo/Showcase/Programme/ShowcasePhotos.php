<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Programme;

use GdImage;
use Illuminate\Http\UploadedFile;

/**
 * The gallery photos of the showcase: drawn scenes of a LAN hall with bare
 * GD, the same dependency the media library's thumbnail step already needs,
 * so no image has to be shipped and none is fetched from anywhere.
 *
 * A scene is a gradient wall, a table row with glowing monitors, a few head
 * and shoulder silhouettes and a title band; `$variant` moves the glow
 * colour, the number of seats and the people, so the six photos of one
 * gallery are told apart in the grid.
 */
final class ShowcasePhotos
{
    public const int WIDTH = 1200;

    public const int HEIGHT = 800;

    /**
     * A JPEG on disk, wrapped as an upload so it travels the production
     * upload path untouched. The caller removes the temp file afterwards.
     *
     * @param  array{int, int, int}  $accent  the scene's base colour
     */
    public function make(string $filename, string $title, array $accent, int $variant): UploadedFile
    {
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);

        $this->wall($image, $accent);
        $this->floor($image, $accent);
        $this->tables($image, $accent, $variant);
        $this->people($image, $variant);
        $this->titleBand($image, $title, $accent);

        $path = (string) tempnam(sys_get_temp_dir(), 'konventix-showcase-photo-');
        imagejpeg($image, $path, 82);

        // `test: true` skips the is_uploaded_file() check: the file comes
        // from this process, not from a POST.
        return new UploadedFile($path, $filename, 'image/jpeg', test: true);
    }

    /**
     * @param  array{int, int, int}  $accent
     */
    private function wall(GdImage $image, array $accent): void
    {
        $horizon = (int) (self::HEIGHT * 0.58);

        for ($y = 0; $y < $horizon; $y += 4) {
            $mix = $y / $horizon;
            $colour = $this->colour($image, (int) ($accent[0] * (0.22 + 0.30 * $mix)), (int) ($accent[1] * (0.22 + 0.30 * $mix)), (int) ($accent[2] * (0.22 + 0.30 * $mix)));
            imagefilledrectangle($image, 0, $y, self::WIDTH, $y + 4, $colour);
        }

        // Ceiling lamps: two rows of pale rectangles.
        $lamp = $this->colour($image, 235, 240, 245);

        foreach ([70, 150] as $y) {
            for ($x = 90; $x < self::WIDTH; $x += 220) {
                imagefilledrectangle($image, $x, $y, $x + 90, $y + 10, $lamp);
            }
        }
    }

    /**
     * @param  array{int, int, int}  $accent
     */
    private function floor(GdImage $image, array $accent): void
    {
        $horizon = (int) (self::HEIGHT * 0.58);
        $floor = $this->colour($image, (int) ($accent[0] * 0.12), (int) ($accent[1] * 0.12), (int) ($accent[2] * 0.12));
        imagefilledrectangle($image, 0, $horizon, self::WIDTH, self::HEIGHT, $floor);

        $line = $this->colour($image, (int) ($accent[0] * 0.28), (int) ($accent[1] * 0.28), (int) ($accent[2] * 0.28));

        for ($y = $horizon + 30; $y < self::HEIGHT; $y += 46) {
            imagefilledrectangle($image, 0, $y, self::WIDTH, $y + 2, $line);
        }
    }

    /**
     * @param  array{int, int, int}  $accent
     */
    private function tables(GdImage $image, array $accent, int $variant): void
    {
        $glow = match ($variant % 4) {
            0 => [96, 220, 255],
            1 => [255, 170, 80],
            2 => [150, 255, 160],
            default => [255, 120, 200],
        };

        $tableTop = $this->colour($image, 214, 190, 150);
        $tableLeg = $this->colour($image, 70, 60, 50);
        $frame = $this->colour($image, 28, 30, 36);
        $screen = $this->colour($image, $glow[0], $glow[1], $glow[2]);
        $seats = 6 - ($variant % 3);
        $gap = (int) ((self::WIDTH - 160) / $seats);

        foreach ([0.60, 0.74] as $row => $depth) {
            $y = (int) (self::HEIGHT * $depth);
            imagefilledrectangle($image, 40, $y, self::WIDTH - 40, $y + 22, $tableTop);
            imagefilledrectangle($image, 70, $y + 22, 84, $y + 120, $tableLeg);
            imagefilledrectangle($image, self::WIDTH - 84, $y + 22, self::WIDTH - 70, $y + 120, $tableLeg);

            for ($seat = 0; $seat < $seats; $seat++) {
                $x = 100 + $seat * $gap;
                $width = $row === 0 ? 96 : 120;
                $height = $row === 0 ? 58 : 74;
                imagefilledrectangle($image, $x, $y - $height - 8, $x + $width, $y - 8, $frame);
                imagefilledrectangle($image, $x + 5, $y - $height - 3, $x + $width - 5, $y - 13, $screen);
                imagefilledrectangle($image, $x + (int) ($width / 2) - 6, $y - 8, $x + (int) ($width / 2) + 6, $y, $frame);
            }
        }
    }

    private function people(GdImage $image, int $variant): void
    {
        $skin = [$this->colour($image, 240, 200, 170), $this->colour($image, 200, 150, 110), $this->colour($image, 150, 100, 70)];
        $shirt = [$this->colour($image, 40, 60, 90), $this->colour($image, 110, 40, 60), $this->colour($image, 40, 90, 70), $this->colour($image, 80, 80, 90)];
        $count = 3 + ($variant % 3);

        for ($person = 0; $person < $count; $person++) {
            $x = 150 + (int) (($person + 0.5) * (self::WIDTH - 300) / $count) + (($variant * 37 + $person * 53) % 40) - 20;
            $baseline = (int) (self::HEIGHT * 0.90);
            imagefilledellipse($image, $x, $baseline - 150, 74, 74, $skin[($person + $variant) % 3]);
            imagefilledellipse($image, $x, $baseline - 30, 150, 190, $shirt[($person + $variant) % 4]);
        }
    }

    /**
     * @param  array{int, int, int}  $accent
     */
    private function titleBand(GdImage $image, string $title, array $accent): void
    {
        $band = [(int) ($accent[0] * 0.35), (int) ($accent[1] * 0.35), (int) ($accent[2] * 0.35)];
        $bandHeight = 84;
        $bandColour = $this->colour($image, ...$band);
        imagefilledrectangle($image, 0, self::HEIGHT - $bandHeight, self::WIDTH, self::HEIGHT, $bandColour);

        // GD's built-in fonts are tiny: the label is drawn once on a canvas
        // of the band's colour and scaled up, as the media seeder does.
        $label = mb_substr($title, 0, 44);
        $textWidth = max(1, imagefontwidth(5) * mb_strlen($label));
        $textHeight = max(1, imagefontheight(5));
        $canvas = imagecreatetruecolor($textWidth, $textHeight);
        imagefilledrectangle($canvas, 0, 0, $textWidth, $textHeight, $this->colour($canvas, ...$band));
        imagestring($canvas, 5, 0, 0, $label, $this->colour($canvas, 255, 255, 255));

        $scale = max(2, min(4, (int) floor((self::WIDTH - 80) / $textWidth)));
        $scaledWidth = $textWidth * $scale;
        $scaledHeight = $textHeight * $scale;

        imagecopyresampled(
            $image,
            $canvas,
            40,
            self::HEIGHT - $bandHeight + (int) (($bandHeight - $scaledHeight) / 2),
            0,
            0,
            $scaledWidth,
            $scaledHeight,
            $textWidth,
            $textHeight,
        );
    }

    /**
     * A palette entry as a GD colour index, clamped; an exhausted palette
     * (`imagecolorallocate()` answering false) falls back to index 0 so a
     * photo is never worth failing the seed over.
     */
    private function colour(GdImage $image, int $red, int $green, int $blue): int
    {
        $colour = imagecolorallocate($image, max(0, min(255, $red)), max(0, min(255, $green)), max(0, min(255, $blue)));

        return $colour === false ? 0 : $colour;
    }
}
