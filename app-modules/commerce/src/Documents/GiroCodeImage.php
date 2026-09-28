<?php

declare(strict_types=1);

namespace Konventix\Commerce\Documents;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Encoder\QrCode;
use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use Konventix\Commerce\Settlement\GiroCodePayload;

/**
 * The GiroCode as an image, in the forms its readers need (the same split
 * `Admission\Documents\TicketQr` makes): inline SVG for the order page and
 * as the mail's text-safe attachment, PNG for dompdf, which inlines a
 * `data:` URI and needs no network.
 *
 * Error correction M, as EPC069-12 recommends. Encoded without an ECI
 * header: the character set is already declared on the payload's third
 * line, and an ECI segment ahead of it trips some banking-app scanners —
 * so this calls the encoder directly instead of `Writer::writeString()`,
 * which cannot turn the header off. A four-module quiet zone is kept on
 * both forms (the QR standard's own margin), because the SVG may be opened
 * on its own, outside any padded card.
 */
final class GiroCodeImage
{
    public const int SIZE_PX = 240;

    public const int QUIET_ZONE_MODULES = 4;

    public function svg(GiroCodePayload $payload): string
    {
        $renderer = new ImageRenderer(
            new RendererStyle(self::SIZE_PX, self::QUIET_ZONE_MODULES),
            new SvgImageBackEnd,
        );

        // The XML declaration is for a file on disk, not markup inlined into
        // a page (`v-html`) — dropped, as `TicketQr` does.
        return (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $renderer->render($this->encode($payload)));
    }

    public function png(GiroCodePayload $payload): string
    {
        return (new GDLibRenderer(self::SIZE_PX, self::QUIET_ZONE_MODULES, 'png'))->render($this->encode($payload));
    }

    public function pngDataUri(GiroCodePayload $payload): string
    {
        return 'data:image/png;base64,'.base64_encode($this->png($payload));
    }

    private function encode(GiroCodePayload $payload): QrCode
    {
        return Encoder::encode($payload->toString(), ErrorCorrectionLevel::M(), 'UTF-8', null, false);
    }
}
