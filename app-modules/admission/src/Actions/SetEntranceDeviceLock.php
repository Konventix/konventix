<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Doors\DeviceLockHash;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\EntranceDeviceLockChanged;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use SensitiveParameter;

/**
 * Sets, changes or removes a door device's PIN lock and its idle time (#657,
 * D-LCK-01..06). Authorized like the page's other device actions
 * (`manage-checkpoints`, on rows of the console brand).
 *
 * A null `$pin` leaves the PIN as it is, `$removePin` takes it away; asking
 * for both at once is a mistake the caller sees as a validation error. The PIN
 * itself is hashed here and never stored, logged or audited (D-LCK-03). The
 * door picks the change up with its next sync (D-LCK-07); a revoked device has
 * nothing left to lock.
 */
final class SetEntranceDeviceLock implements AuthorizesRows, AuthorizingAction
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;

    /** Minutes the door may sit idle before it locks itself; 0 is "never". */
    public const array IDLE_MINUTES = [0, 1, 5, 15];

    public const int DEFAULT_IDLE_MINUTES = 5;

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
    public function handle(EntranceDevice $device, #[SensitiveParameter] ?string $pin, bool $removePin, int $idleMinutes, string $actorUserId): void
    {
        if ($device->isRevoked()) {
            throw ValidationException::withMessages([
                'pin' => __('A revoked device cannot be changed.'),
            ]);
        }

        if (! in_array($idleMinutes, self::IDLE_MINUTES, true)) {
            throw ValidationException::withMessages([
                'idleMinutes' => __('Choose one of the offered idle times.'),
            ]);
        }

        if ($pin !== null && $pin !== '' && $removePin) {
            throw ValidationException::withMessages([
                'pin' => __('Enter a new PIN or remove the PIN, not both.'),
            ]);
        }

        if ($pin !== null && $pin !== '' && ! $this->isValidPin($pin)) {
            throw ValidationException::withMessages([
                'pin' => __('The PIN must be :min to :max digits.', ['min' => DeviceLockHash::MIN_DIGITS, 'max' => DeviceLockHash::MAX_DIGITS]),
            ]);
        }

        DB::transaction(function () use ($device, $pin, $removePin, $idleMinutes, $actorUserId): void {
            $locked = EntranceDevice::withoutBrandScope()
                ->where('brand_id', $device->brand_id)
                ->whereKey($device->id)
                ->lockForUpdate()
                ->firstOrFail();

            $had = $locked->hasLockPin();
            $change = 'unchanged';

            if ($pin !== null && $pin !== '') {
                $hashed = DeviceLockHash::make($pin);
                $locked->forceFill([
                    'lock_pin_salt' => $hashed['salt'],
                    'lock_pin_hash' => $hashed['hash'],
                    'lock_pin_iterations' => $hashed['iterations'],
                ]);
                $change = $had ? 'changed' : 'set';
            } elseif ($removePin && $had) {
                $locked->forceFill([
                    'lock_pin_salt' => null,
                    'lock_pin_hash' => null,
                    'lock_pin_iterations' => null,
                ]);
                $change = 'removed';
            }

            $idleChanged = $locked->lock_idle_minutes !== $idleMinutes;

            if ($change === 'unchanged' && ! $idleChanged) {
                return;
            }

            $locked->forceFill(['lock_idle_minutes' => $idleMinutes])->save();

            $this->announce(new EntranceDeviceLockChanged(
                deviceId: $locked->id,
                checkpointId: $locked->checkpoint_id,
                eventId: (string) Checkpoint::withoutBrandScope()
                    ->where('brand_id', $locked->brand_id)
                    ->whereKey($locked->checkpoint_id)
                    ->value('event_id'),
                brandId: $locked->brand_id,
                actorUserId: $actorUserId,
                label: $locked->label,
                pin: $change,
                idleMinutes: $idleMinutes,
            ));
        });
    }

    private function isValidPin(#[SensitiveParameter] string $pin): bool
    {
        return preg_match('/^[0-9]{'.DeviceLockHash::MIN_DIGITS.','.DeviceLockHash::MAX_DIGITS.'}$/', $pin) === 1;
    }
}
