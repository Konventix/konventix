<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\EntranceDeviceCreated;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\CheckpointLane;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Support\IssuedDevice;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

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
 * `brand_id` is `forceFill`ed from the event summary's brand — the admin host
 * has no ambient one (ADR-0029) — and never mass-assigned (ADR-0010).
 */
final class CreateEntranceDevice implements AuthorizesRows, AuthorizingAction
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;

    public const string DEFAULT_CHECKPOINT_NAME = 'Haupteingang';

    public static function capability(): BackedEnum
    {
        return Permission::ManageCheckpoints;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @throws ValidationException
     */
    public function handle(
        EventSummary $event,
        string $label,
        ?string $checkpointId,
        CarbonInterface $expiresAt,
        string $actorUserId,
        ?string $laneId = null,
    ): IssuedDevice {
        if ($expiresAt->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages([
                'expiresAt' => __('The device must be valid until a moment in the future.'),
            ]);
        }

        $brandId = $event->brand_id;
        $eventId = $event->event_id;

        return DB::transaction(function () use ($brandId, $eventId, $label, $checkpointId, $laneId, $expiresAt, $actorUserId): IssuedDevice {
            $checkpoint = $checkpointId === null
                ? $this->firstOrCreateDoor($brandId, $eventId)
                : $this->door($brandId, $eventId, $checkpointId);

            // The lane must be one of the chosen checkpoint (D-BDG-13).
            if ($laneId !== null && ! CheckpointLane::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('checkpoint_id', $checkpoint->id)
                ->whereKey($laneId)
                ->exists()) {
                throw ValidationException::withMessages([
                    'laneId' => __('Choose a lane of this device’s checkpoint.'),
                ]);
            }

            $token = Str::random(48);

            $device = new EntranceDevice([
                'checkpoint_id' => $checkpoint->id,
                'lane_id' => $laneId,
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
