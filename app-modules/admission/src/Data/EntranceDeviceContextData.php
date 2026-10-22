<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EventStation;
use Konventix\Admission\Models\EventSummary;
use Spatie\LaravelData\Data;

/**
 * What the delta says about the device itself (entrance PWA design §5.2):
 * the event it serves, the door it sits at and its own label and expiry. It
 * is what lets a freshly paired tablet show "Kon Fest 2026 · North gate ·
 * Tablet 1" without anybody typing an event id. Nothing here names a person.
 * `checkpoint.hands_over_pickups` tells the device it sits at a pickup point
 * and may offer the pickup mode (ADR-0087 point 6); the server decides again
 * on every pickup request. `checkpoint.station` says where on the event's
 * plan the door stands (D-ADM-09, #620): the station's name and type, and
 * null when the door has none or its station has left the plan (withdrawn,
 * switched off or removed) — the device shows nothing then. No ids beyond what
 * the device already holds and nothing personal.
 * Not a TypeScript type: the door client is a standalone bundle with its own
 * response types in `lib/sync.ts`.
 */
final class EntranceDeviceContextData extends Data
{
    /**
     * @param  array{id: string, name: string, timezone: string}  $event
     * @param  array{id: string, name: string, hands_over_pickups: bool, station: array{name: string, type: string}|null}  $checkpoint
     * @param  array{label: string, expires_at: string|null}  $device
     */
    public function __construct(
        public readonly array $event,
        public readonly array $checkpoint,
        public readonly array $device,
    ) {}

    /**
     * @param  EventStation|null  $station  the door's station when it is on the plan now; the caller decides that
     */
    public static function ofDevice(EntranceDevice $device, Checkpoint $checkpoint, ?EventSummary $summary, ?EventStation $station = null): self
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
                'station' => $station === null ? null : ['name' => $station->name, 'type' => $station->type],
            ],
            device: [
                'label' => $device->label,
                'expires_at' => $device->expires_at?->toIso8601String(),
            ],
        );
    }
}
