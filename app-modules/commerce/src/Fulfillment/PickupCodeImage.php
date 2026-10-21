<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;

/**
 * The QR of a pickup code (F5c, ADR-0087 point 5), server-side as SVG — the
 * order page inlines it and the pickup mails attach it, the same form
 * `GiroCodeImage` and Admission's `TicketQr` use. The content is
 * `PickupCode::qrPayload()`, `KVXP1.XXXX-XXXX`: no secret, no signature, the
 * code alone (D-COM-23).
 *
 * Error correction M: the payload is fifteen characters, so even M leaves a
 * small, quickly scanned symbol that survives a cracked phone screen. A
 * four-module quiet zone is kept (the QR standard's own margin) because the
 * SVG may be opened on its own, outside any padded card.
 */
final class PickupCodeImage
{
    public const int SIZE_PX = 256;

    public const int QUIET_ZONE_MODULES = 4;

    /** The mails' attachment name. */
    public const string ATTACHMENT = 'pickup-code.svg';

    public function svg(string $code): string
    {
        $renderer = new ImageRenderer(
            new RendererStyle(self::SIZE_PX, self::QUIET_ZONE_MODULES),
            new SvgImageBackEnd,
        );

        $qr = Encoder::encode(PickupCode::qrPayload($code), ErrorCorrectionLevel::M(), 'UTF-8', null, false);

        // The XML declaration is for a file on disk, not markup inlined into
        // a page (`v-html`) — dropped, as `GiroCodeImage` does. The mail
        // attachment is a plain SVG document and works without it.
        return (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $renderer->render($qr));
    }
}
