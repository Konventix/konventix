<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Carbon\CarbonInterface;
use Konventix\Admission\Models\EntranceDevice;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the Devices tab (entrance PWA design §4.2): label, door, last
 * seen, status, who created it and when. `status` is what the API would say
 * right now — revoked wins over expired, and a legacy row with no expiry is
 * active. Instants go out as ISO 8601 (`.ai/rules/js.md`).
 */
#[TypeScript]
final class EntranceDeviceRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly ?string $checkpointName,
        public readonly ?string $checkpointId,
        public readonly ?string $laneId,
        public readonly ?string $laneName,
        #[LiteralTypeScriptType("'active' | 'revoked' | 'expired'")]
        public readonly string $status,
        public readonly ?string $lastSeenAt,
        public readonly ?string $expiresAt,
        public readonly ?string $createdByName,
        public readonly string $createdAt,
        /** Whether the door has a PIN lock (#657); the PIN, its salt and its hash never leave the server. */
        public readonly bool $hasLockPin = false,
        /** Minutes of idleness before the door locks itself; 0 is never. */
        public readonly int $lockIdleMinutes = 5,
    ) {}

    public static function ofDevice(EntranceDevice $device, ?string $checkpointName, ?string $createdByName, CarbonInterface $now, ?string $laneName = null): self
    {
        $status = match (true) {
            $device->isRevoked() => 'revoked',
            ! $device->isUsableAt($now) => 'expired',
            default => 'active',
        };

        return new self(
            id: $device->id,
            label: $device->label,
            checkpointName: $checkpointName,
            checkpointId: $device->checkpoint_id,
            laneId: $device->lane_id,
            laneName: $laneName,
            status: $status,
            lastSeenAt: $device->last_seen_at?->toIso8601String(),
            expiresAt: $device->expires_at?->toIso8601String(),
            createdByName: $createdByName,
            createdAt: $device->created_at?->toIso8601String() ?? $now->toIso8601String(),
            hasLockPin: $device->hasLockPin(),
            lockIdleMinutes: $device->lock_idle_minutes,
        );
    }

    /**
     * The tab's rows: each device with its door, creator and lane named, all
     * looked up once by the caller.
     *
     * @param  iterable<EntranceDevice>  $devices
     * @param  array<string, string>|\ArrayAccess<string, string>  $doorNames  by checkpoint id
     * @param  array<string, string|null>  $creators  by user id
     * @param  array<string, string>|\ArrayAccess<string, string>  $laneNames  by lane id
     * @return list<self>
     */
    public static function ofDevices(iterable $devices, array|\ArrayAccess $doorNames, array $creators, array|\ArrayAccess $laneNames, CarbonInterface $now): array
    {
        $rows = [];

        foreach ($devices as $device) {
            $rows[] = self::ofDevice(
                $device,
                $doorNames[$device->checkpoint_id] ?? null,
                $device->created_by_user_id === null ? null : ($creators[$device->created_by_user_id] ?? null),
                $now,
                $device->lane_id === null ? null : ($laneNames[$device->lane_id] ?? null),
            );
        }

        return $rows;
    }
}
