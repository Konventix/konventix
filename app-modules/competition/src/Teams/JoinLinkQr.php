<?php

declare(strict_types=1);

namespace Konventix\Competition\Teams;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * The join link as a QR code (D-CMP-47): a teammate standing next to the
 * captain scans it with a phone camera instead of retyping eight characters.
 *
 * Server-rendered SVG with `bacon/bacon-qr-code`, the library Admission's
 * ticket and Commerce's GiroCode already use (ADR-0004: a vendor package, not
 * a module's class), so the front end needs no QR dependency. A four-module
 * quiet zone (the QR standard's own margin) keeps the code readable on a dark
 * page. The XML declaration is for a file, not for markup inlined into a
 * page, and is dropped.
 */
final class JoinLinkQr
{
    public const int SIZE_PX = 240;

    public const int QUIET_ZONE_MODULES = 4;

    public function svg(string $url): string
    {
        $writer = new Writer(new ImageRenderer(
            new RendererStyle(self::SIZE_PX, self::QUIET_ZONE_MODULES),
            new SvgImageBackEnd,
        ));

        return (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $writer->writeString($url));
    }
}
