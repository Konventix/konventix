<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Encoder\QrCode;
use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;

/**
 * The QR of a pickup code (F5c, ADR-0087 point 5), server-side in the two
 * forms its readers need (the split `GiroCodeImage` and Admission's `TicketQr`
 * make): inline SVG for the order page, and PNG for the pickup mails, where it
 * is embedded in the body (`cid:`) because Gmail and Outlook show a PNG and not
 * an SVG attachment. The content is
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

    /** The mails' inline image: its file name and the Content-ID the body's `cid:` names. */
    public const string ATTACHMENT = 'pickup-code.png';

    public const string CONTENT_ID = 'pickup-code@konventix.invalid';

    public function svg(string $code): string
    {
        $renderer = new ImageRenderer(
            new RendererStyle(self::SIZE_PX, self::QUIET_ZONE_MODULES),
            new SvgImageBackEnd,
        );

        $qr = $this->encode($code);

        // The XML declaration is for a file on disk, not markup inlined into
        // a page (`v-html`) — dropped, as `GiroCodeImage` does. The mail
        // attachment is a plain SVG document and works without it.
        return (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $renderer->render($qr));
    }

    /**
     * The PNG bytes, for the mails: a few kilobytes, rendered with GD.
     */
    public function png(string $code): string
    {
        return (new GDLibRenderer(self::SIZE_PX, self::QUIET_ZONE_MODULES, 'png'))->render($this->encode($code));
    }

    private function encode(string $code): QrCode
    {
        return Encoder::encode(PickupCode::qrPayload($code), ErrorCorrectionLevel::M(), 'UTF-8', null, false);
    }
}
