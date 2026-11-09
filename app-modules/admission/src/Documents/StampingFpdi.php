<?php

declare(strict_types=1);

namespace Konventix\Admission\Documents;

use setasign\Fpdi\Fpdi;

/**
 * FPDI with the one mark the A6 badge gets: a diagonal TESTSYSTEM across a
 * page, in red, off production (#72). FPDF has no transparency, so the mark
 * is thin outline text, readable over the artwork without hiding it.
 */
final class StampingFpdi extends Fpdi
{
    public function stampTestSystem(float $width, float $height): void
    {
        $this->SetFont('Helvetica', 'B', 34);
        $this->SetDrawColor(220, 38, 38);
        $this->SetTextColor(220, 38, 38);

        $angle = rad2deg(atan2($height, $width)) * 0.7;
        $radians = deg2rad($angle);
        $cos = cos($radians);
        $sin = sin($radians);
        $text = 'TESTSYSTEM';
        $half = $this->GetStringWidth($text) / 2;
        $cx = $width / 2;
        $cy = $height / 2;
        $k = $this->k;

        // Rotate about the page centre, then draw the text centred on it.
        $this->_out(sprintf(
            'q %.5F %.5F %.5F %.5F %.2F %.2F cm 1 Tr 0.6 w',
            $cos, $sin, -$sin, $cos,
            $cx * $k - ($cx * $k * $cos - ($this->h - $cy) * $k * $sin),
            ($this->h - $cy) * $k - ($cx * $k * $sin + ($this->h - $cy) * $k * $cos),
        ));
        $this->Text($cx - $half, $cy, $text);
        $this->_out('Q');
        $this->SetTextColor(0);
    }
}
