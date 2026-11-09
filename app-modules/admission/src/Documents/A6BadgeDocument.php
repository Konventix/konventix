<?php

declare(strict_types=1);

namespace Konventix\Admission\Documents;

use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;
use Throwable;

/**
 * The A6 badge (#759, D-BDG-14, D-BDG-29): a two-sided PDF the operator
 * uploads, the same for everybody and carrying no personal data. Konventix
 * checks it on upload and hands out copies of it; it draws nothing of its own
 * on it, except the TESTSYSTEM mark off production (#72), so a badge printed
 * from a test instance never passes for a real one.
 *
 * Copies are made with FPDI: the batch print is one PDF with one copy per
 * ticket, both sides, so a duplex printer prints every ticket's front and
 * back in turn. Nothing is stored, the file is composed per request.
 *
 * The free FPDI parser cannot read every PDF: one saved with compressed
 * cross-reference streams (PDF 1.5 and later, as some design tools write
 * them) is refused with a hint to save it as PDF 1.4 or print it to PDF.
 */
final class A6BadgeDocument
{
    /** A6 in millimetres, and how far a page may be off (rounding of design tools). */
    public const float WIDTH_MM = 105.0;

    public const float HEIGHT_MM = 148.0;

    public const float TOLERANCE_MM = 2.0;

    /**
     * What the PDF's two pages are, or why it is not an A6 badge.
     *
     * @return array{orientation: 'P'|'L', width: float, height: float}
     *
     * @throws InvalidA6Pdf
     */
    public function inspect(string $bytes): array
    {
        $pdf = new Fpdi;

        try {
            $pages = $pdf->setSourceFile(StreamReader::createByString($bytes));
        } catch (Throwable) {
            throw new InvalidA6Pdf(__('The file could not be read as a PDF. If it was saved with a recent design tool, save it again as PDF 1.4 or print it to PDF.'));
        }

        if ($pages !== 2) {
            throw new InvalidA6Pdf(__('The badge PDF must have exactly two pages, front and back.'));
        }

        $sizes = [];

        foreach ([1, 2] as $number) {
            try {
                $size = $pdf->getTemplateSize($pdf->importPage($number));
            } catch (Throwable) {
                throw new InvalidA6Pdf(__('The file could not be read as a PDF. If it was saved with a recent design tool, save it again as PDF 1.4 or print it to PDF.'));
            }

            if (! is_array($size)) {
                throw new InvalidA6Pdf(__('The file could not be read as a PDF. If it was saved with a recent design tool, save it again as PDF 1.4 or print it to PDF.'));
            }

            $sizes[] = ['width' => (float) $size['width'], 'height' => (float) $size['height']];
        }

        $portrait = fn (array $size): bool => $this->isA6($size['width'], $size['height']);
        $landscape = fn (array $size): bool => $this->isA6($size['height'], $size['width']);

        foreach ([[$portrait, 'P'], [$landscape, 'L']] as [$test, $orientation]) {
            if ($test($sizes[0]) && $test($sizes[1])) {
                return ['orientation' => $orientation, 'width' => $sizes[0]['width'], 'height' => $sizes[0]['height']];
            }
        }

        throw new InvalidA6Pdf(__('Both pages must be A6 (105 x 148 mm), turned the same way.'));
    }

    /**
     * The badge as one PDF with `$copies` copies, front and back each.
     *
     * @throws InvalidA6Pdf
     */
    public function copies(string $bytes, int $copies, bool $testSystem): string
    {
        $pdf = new StampingFpdi;
        $pdf->SetAutoPageBreak(false);

        try {
            $pdf->setSourceFile(StreamReader::createByString($bytes));

            for ($copy = 0; $copy < max(1, $copies); $copy++) {
                foreach ([1, 2] as $number) {
                    $template = $pdf->importPage($number);
                    $size = $pdf->getTemplateSize($template);

                    if (! is_array($size)) {
                        throw new InvalidA6Pdf(__('The file could not be read as a PDF. If it was saved with a recent design tool, save it again as PDF 1.4 or print it to PDF.'));
                    }

                    $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $pdf->useTemplate($template);

                    if ($testSystem) {
                        $pdf->stampTestSystem((float) $size['width'], (float) $size['height']);
                    }
                }
            }

            return $pdf->Output('S');
        } catch (InvalidA6Pdf $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new InvalidA6Pdf(__('The file could not be read as a PDF. If it was saved with a recent design tool, save it again as PDF 1.4 or print it to PDF.'));
        }
    }

    private function isA6(float $width, float $height): bool
    {
        return abs($width - self::WIDTH_MM) <= self::TOLERANCE_MM && abs($height - self::HEIGHT_MM) <= self::TOLERANCE_MM;
    }
}
