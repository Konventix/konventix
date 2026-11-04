<?php

declare(strict_types=1);

namespace Konventix\Admission\Labels;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use GdImage;
use RuntimeException;

/**
 * Draws the badge label as a 1-bit black and white PNG (#655, D-BDG-08): a
 * Dymo 99014 label (101 x 54 mm) on a LabelWriter 550 at 300 dpi. The printer
 * cannot reach the label's edge: its PPD gives an imageable area of 145.92 x
 * 266.16 pt, which is 608 x 1109 px and exactly the size of this image. Filling
 * that area means no driver has a reason to scale or clip it, either of which
 * would ruin a 1-bit QR. The same image
 * is the preview in the visitor's badge settings and the print.
 *
 * A thermal printer has no greys, so the canvas is a two-colour palette image
 * and every text is drawn with a negative colour index, which switches GD's
 * anti-aliasing off: black or white, nothing between. GD writes a palette of
 * two colours as a 1-bit PNG.
 *
 * The QR is drawn module by module with filled rectangles at an integer scale,
 * so its edges are exact. Layout: QR on the left (about 30 mm), the username
 * large, then name, seat and up to two handles; the ticket type as a white-on-
 * black band at the bottom right. A small margin on top of the printer's own.
 *
 * Bundled font: DejaVu Sans (resources/fonts, license beside it).
 */
final class BadgeLabelRenderer
{
    public const int WIDTH = 1109;

    public const int HEIGHT = 608;

    /** What the label is drawn for: the LabelWriter 550's print head. */
    public const int DPI = 300;

    private const int MARGIN = 16;

    private const int QR_BOX = 354;

    private const int QUIET_MODULES = 2;

    private const int MAX_HANDLES = 2;

    /**
     * @param  int  $rotate  0 for reading orientation, 90 for the feed orientation
     *                       of the LabelWriter 550 (clockwise: the label's left edge ends up on top)
     */
    public function png(BadgeFields $fields, int $rotate = 0): string
    {
        $image = imagecreate(self::WIDTH, self::HEIGHT);
        $white = (int) imagecolorallocate($image, 255, 255, 255);
        $black = (int) imagecolorallocate($image, 0, 0, 0);
        imagefill($image, 0, 0, $white);

        $this->draw($image, $fields, $white, $black);

        if ($rotate === 90) {
            $image = $this->rotated($image);
        }

        // Say what it is drawn for. GD's default of 96 dpi would make a print
        // path that honours the metadata scale the label to three times its size.
        imageresolution($image, self::DPI, self::DPI);

        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();

        return $bytes;
    }

    private function draw(GdImage $image, BadgeFields $fields, int $white, int $black): void
    {
        $left = self::MARGIN;

        if ($fields->qrUrl !== null && $fields->qrUrl !== '') {
            $this->drawQr($image, $fields->qrUrl, self::MARGIN, (int) ((self::HEIGHT - self::QR_BOX) / 2), $black);
            $left = self::MARGIN + self::QR_BOX + self::MARGIN;
        }

        $right = self::WIDTH - self::MARGIN;
        $width = $right - $left;
        $bandHeight = 0;

        if ($fields->ticketType !== null && $fields->ticketType !== '') {
            $bandHeight = 112;
            $top = self::HEIGHT - self::MARGIN - $bandHeight;
            // White on black without anti-aliasing: GD switches it off for a
            // NEGATIVE colour index, and white is index 0, whose negative is
            // 0 again. So the text is drawn black on white and the band is
            // inverted pixel by pixel.
            $this->textLine($image, $fields->ticketType, true, 64, 40, $left + 24, $top, $width - 48, $bandHeight, -$black, centre: true);
            $this->invert($image, $left, $top, $right - 1, $top + $bandHeight - 1, $white, $black);
        }

        $y = self::MARGIN;
        $limit = self::HEIGHT - self::MARGIN - ($bandHeight > 0 ? $bandHeight + 16 : 0);

        $primary = $fields->username ?? $fields->name;
        $secondary = $fields->username !== null ? $fields->name : null;

        if ($primary !== null && $primary !== '') {
            $y += $this->textLine($image, $primary, true, 140, 56, $left, $y, $width, 160, -$black);
        }

        foreach ([$secondary, $fields->seatLine] as $line) {
            if ($line !== null && $line !== '' && $y + 70 <= $limit) {
                $y += $this->textLine($image, $line, false, 54, 30, $left, $y, $width, 72, -$black);
            }
        }

        foreach (array_slice($fields->socialHandles, 0, self::MAX_HANDLES) as $handle) {
            if ($y + 52 <= $limit) {
                $y += $this->textLine($image, ucfirst($handle['network']).': '.$handle['handle'], false, 38, 22, $left, $y, $width, 52, -$black);
            }
        }
    }

    private function invert(GdImage $image, int $x0, int $y0, int $x1, int $y1, int $white, int $black): void
    {
        for ($y = $y0; $y <= $y1; $y++) {
            for ($x = $x0; $x <= $x1; $x++) {
                imagesetpixel($image, $x, $y, imagecolorat($image, $x, $y) === $black ? $white : $black);
            }
        }
    }

    /**
     * One line of text in a box of `$boxHeight`, vertically centred in it:
     * the largest size from `$maxSize` down to `$minSize` that fits `$width`,
     * and below that an ellipsis. Returns the box height used.
     */
    private function textLine(GdImage $image, string $text, bool $bold, int $maxSize, int $minSize, int $x, int $y, int $width, int $boxHeight, int $color, bool $centre = false): int
    {
        $font = $this->font($bold);
        $size = $maxSize;

        while ($size > $minSize && $this->measure($size, $font, $text) > $width) {
            $size -= 2;
        }

        if ($this->measure($size, $font, $text) > $width) {
            $text = $this->ellipsised($text, $size, $font, $width);
        }

        /** @var array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: int, 7: int} $box */
        $box = imagettfbbox($size, 0, $font, $text);
        $textWidth = $box[2] - $box[0];
        $textHeight = $box[1] - $box[7];
        $baseline = $y + (int) (($boxHeight - $textHeight) / 2) - $box[7];
        $startX = $x - $box[0] + ($centre ? (int) (($width - $textWidth) / 2) : 0);

        imagettftext($image, $size, 0, $startX, $baseline, $color, $font, $text);

        return $boxHeight;
    }

    private function measure(int $size, string $font, string $text): int
    {
        $box = imagettfbbox($size, 0, $font, $text);

        return $box === false ? 0 : $box[2] - $box[0];
    }

    private function ellipsised(string $text, int $size, string $font, int $width): string
    {
        $length = mb_strlen($text);

        while ($length > 1) {
            $length--;
            $candidate = rtrim(mb_substr($text, 0, $length)).'…';

            if ($this->measure($size, $font, $candidate) <= $width) {
                return $candidate;
            }
        }

        return '…';
    }

    private function drawQr(GdImage $image, string $content, int $x, int $y, int $black): void
    {
        $matrix = Encoder::encode($content, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $modules = $matrix->getWidth();
        $scale = max(1, intdiv(self::QR_BOX, $modules + 2 * self::QUIET_MODULES));
        $side = $modules * $scale;
        $originX = $x + intdiv(self::QR_BOX - $side, 2);
        $originY = $y + intdiv(self::QR_BOX - $side, 2);

        for ($row = 0; $row < $modules; $row++) {
            for ($column = 0; $column < $modules; $column++) {
                if ($matrix->get($column, $row) === 1) {
                    imagefilledrectangle(
                        $image,
                        $originX + $column * $scale,
                        $originY + $row * $scale,
                        $originX + ($column + 1) * $scale - 1,
                        $originY + ($row + 1) * $scale - 1,
                        $black,
                    );
                }
            }
        }
    }

    /**
     * 90 degrees clockwise, pixel for pixel on a fresh two-colour palette so
     * the result stays 1-bit however GD's own rotation would resample.
     */
    private function rotated(GdImage $image): GdImage
    {
        $out = imagecreate(self::HEIGHT, self::WIDTH);
        $white = (int) imagecolorallocate($out, 255, 255, 255);
        $black = (int) imagecolorallocate($out, 0, 0, 0);
        imagefill($out, 0, 0, $white);

        for ($y = 0; $y < self::HEIGHT; $y++) {
            for ($x = 0; $x < self::WIDTH; $x++) {
                // The source's black is palette index 1 (allocated second).
                if (imagecolorat($image, $x, $y) === 1) {
                    imagesetpixel($out, self::HEIGHT - 1 - $y, $x, $black);
                }
            }
        }

        return $out;
    }

    private function font(bool $bold): string
    {
        $path = dirname(__DIR__, 2).'/resources/fonts/'.($bold ? 'DejaVuSans-Bold.ttf' : 'DejaVuSans.ttf');

        return is_file($path) ? $path : throw new RuntimeException('Label font missing: '.$path);
    }
}
