<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Documents\TicketQr;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the pairing dialog shows once after a device is created (entrance PWA
 * design §4.2): the token as text and, when the brand has a host, the pairing
 * link and its QR as inline SVG. The QR encodes
 * `<brand origin>/entrance#pair=<token>` — the fragment never reaches a
 * server log. Built from the session's one-time entry and dropped with the
 * response; nothing here is stored.
 */
#[TypeScript]
final class IssuedDevicePairingData extends Data
{
    /** The QR standard's quiet zone, painted by the SVG itself so the code scans in dark mode. */
    private const int QUIET_ZONE_MODULES = 4;

    public function __construct(
        public readonly string $deviceId,
        public readonly string $label,
        public readonly string $token,
        public readonly ?string $pairUrl,
        public readonly ?string $qrSvg,
    ) {}

    /**
     * @param  array{device_id: string, label: string, token: string}  $issued
     */
    public static function ofIssued(array $issued, ?string $brandOrigin, TicketQr $qr): self
    {
        $url = $brandOrigin === null ? null : $brandOrigin.'/entrance#pair='.$issued['token'];

        return new self(
            deviceId: $issued['device_id'],
            label: $issued['label'],
            token: $issued['token'],
            pairUrl: $url,
            qrSvg: $url === null ? null : $qr->svg($url, self::QUIET_ZONE_MODULES),
        );
    }
}
