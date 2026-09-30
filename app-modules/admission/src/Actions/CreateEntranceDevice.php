<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Events\EntranceDeviceCreated;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Support\IssuedDevice;

/**
 * Pairs a new door device (entrance PWA design §4.2, D-ENT-01): generates the
 * token, stores only its SHA-256 hash, and returns the plaintext once inside
 * an `IssuedDevice` for the caller to show and drop.
 *
 * The checkpoint is always a **door** of this brand and event
 * (`Checkpoint::doors()`); the console checkpoint is never offered. Without a
 * `$checkpointId` the event's oldest door is used, and an event with no door
 * gets one named "Haupteingang" in the same transaction.
 *
 * `brand_id` is `forceFill`ed from the caller's brand — the admin host has no
 * ambient one (ADR-0029) — and never mass-assigned (ADR-0010).
 */
final class CreateEntranceDevice
{
    use AnnouncesAfterCommit;

    public const string DEFAULT_CHECKPOINT_NAME = 'Haupteingang';

    /**
     * @throws ValidationException
     */
    public function handle(
        string $brandId,
        string $eventId,
        string $label,
        ?string $checkpointId,
        CarbonInterface $expiresAt,
        string $actorUserId,
    ): IssuedDevice {
        if ($expiresAt->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages([
                'expiresAt' => __('The device must be valid until a moment in the future.'),
            ]);
        }

        return DB::transaction(function () use ($brandId, $eventId, $label, $checkpointId, $expiresAt, $actorUserId): IssuedDevice {
            $checkpoint = $checkpointId === null
                ? $this->firstOrCreateDoor($brandId, $eventId)
                : $this->door($brandId, $eventId, $checkpointId);

            $token = Str::random(48);

            $device = new EntranceDevice([
                'checkpoint_id' => $checkpoint->id,
                'label' => trim($label),
                'token_hash' => EntranceDevice::hashToken($token),
                'expires_at' => $expiresAt,
                'created_by_user_id' => $actorUserId,
            ]);
            $device->forceFill(['brand_id' => $brandId])->save();

            $this->announce(new EntranceDeviceCreated(
                deviceId: $device->id,
                checkpointId: $checkpoint->id,
                eventId: $eventId,
                brandId: $brandId,
                actorUserId: $actorUserId,
                label: $device->label,
                expiresAt: $expiresAt->toIso8601String(),
            ));

            return new IssuedDevice($device, $token);
        });
    }

    private function door(string $brandId, string $eventId, string $checkpointId): Checkpoint
    {
        return Checkpoint::withoutBrandScope()
            ->doors()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereKey($checkpointId)
            ->first()
            ?? throw ValidationException::withMessages([
                'checkpointId' => __('Choose a door checkpoint of this event.'),
            ]);
    }

    private function firstOrCreateDoor(string $brandId, string $eventId): Checkpoint
    {
        $existing = Checkpoint::withoutBrandScope()
            ->doors()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $checkpoint = new Checkpoint([
            'event_id' => $eventId,
            'name' => self::DEFAULT_CHECKPOINT_NAME,
            'kind' => CheckpointKind::Door,
        ]);
        $checkpoint->forceFill(['brand_id' => $brandId])->save();

        return $checkpoint;
    }
}
