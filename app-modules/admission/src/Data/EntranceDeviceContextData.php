<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EventSummary;
use Spatie\LaravelData\Data;

/**
 * What the delta says about the device itself (entrance PWA design §5.2):
 * the event it serves, the door it sits at and its own label and expiry. It
 * is what lets a freshly paired tablet show "Kon Fest 2026 · North gate ·
 * Tablet 1" without anybody typing an event id. Nothing here names a person.
 * `checkpoint.hands_over_pickups` tells the device it sits at a pickup point
 * and may offer the pickup mode (ADR-0087 point 6); the server decides again
 * on every pickup request.
 * Not a TypeScript type: the door client is a standalone bundle with its own
 * response types in `lib/sync.ts`.
 */
final class EntranceDeviceContextData extends Data
{
    /**
     * @param  array{id: string, name: string, timezone: string}  $event
     * @param  array{id: string, name: string, hands_over_pickups: bool}  $checkpoint
     * @param  array{label: string, expires_at: string|null}  $device
     */
    public function __construct(
        public readonly array $event,
        public readonly array $checkpoint,
        public readonly array $device,
    ) {}

    public static function ofDevice(EntranceDevice $device, Checkpoint $checkpoint, ?EventSummary $summary): self
    {
        return new self(
            event: [
                'id' => $checkpoint->event_id,
                'name' => $summary->name ?? $checkpoint->event_id,
                'timezone' => $summary->timezone ?? (string) config('app.timezone'),
            ],
            checkpoint: [
                'id' => $checkpoint->id,
                'name' => $checkpoint->name,
                'hands_over_pickups' => $checkpoint->handsOverPickups(),
            ],
            device: [
                'label' => $device->label,
                'expires_at' => $device->expires_at?->toIso8601String(),
            ],
        );
    }
}
