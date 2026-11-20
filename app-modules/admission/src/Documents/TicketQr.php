<?php

declare(strict_types=1);

namespace Konventix\Admission\Documents;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * The scan code as an image, in the two forms its two readers need (#292
 * §4.4): inline SVG markup for the ticket page's DOM, and a `data:` URI
 * for dompdf, which ships with no network access and needs every image
 * inlined. Both encode the same string — the admission's current KVX1
 * token (ADR-0061) — so a code scanned off a phone screen and one scanned
 * off paper are the same credential.
 *
 * Both forms carry the QR standard's quiet zone themselves (#813): the SVG's
 * own white background runs four modules past the code on every side. The
 * ticket page used to rely on its container for that border, and in dark
 * mode the container is dark, so the door scanners found no edge to the code.
 */
final class TicketQr
{
    public const int SIZE_PX = 320;

    /** The QR standard's quiet zone, in modules, painted by the image itself. */
    public const int QUIET_ZONE_MODULES = 4;

    public function svg(string $token, int $margin = self::QUIET_ZONE_MODULES): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(self::SIZE_PX, $margin), new SvgImageBackEnd));

        // The XML declaration is for a file, not for markup inlined into
        // an HTML document; dropped so `v-html` gets a bare `<svg>`.
        return (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $writer->writeString($token));
    }

    public function dataUri(string $token): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(self::SIZE_PX, self::QUIET_ZONE_MODULES), new SvgImageBackEnd));

        return 'data:image/svg+xml;base64,'.base64_encode($writer->writeString($token));
    }
}
