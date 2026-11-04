<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\LabelStation;
use Konventix\Admission\Support\IssuedLabelStation;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Enrols a label station (#655, D-BDG-02): the token is generated here, only
 * its SHA-256 hash is stored, and the plaintext goes back once inside an
 * `IssuedLabelStation`. Mirrors `CreateEntranceDevice` (ADR-0033) with the
 * same capability, `manage-checkpoints`.
 *
 * Bound to a door checkpoint of the event, or to none: an event-wide station
 * takes the labels of every door that has no station of its own.
 */
final class CreateLabelStation implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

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
        int $rotate,
        CarbonInterface $expiresAt,
        string $actorUserId,
    ): IssuedLabelStation {
        if ($expiresAt->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages([
                'expiresAt' => __('The station must be valid until a moment in the future.'),
            ]);
        }

        if (! in_array($rotate, [0, 90], true)) {
            throw ValidationException::withMessages(['rotate' => __('Choose 0 or 90 degrees.')]);
        }

        if ($checkpointId !== null) {
            $exists = Checkpoint::withoutBrandScope()
                ->doors()
                ->where('brand_id', $event->brand_id)
                ->where('event_id', $event->event_id)
                ->whereKey($checkpointId)
                ->exists();

            if (! $exists) {
                throw ValidationException::withMessages([
                    'checkpointId' => __('Choose a door checkpoint of this event.'),
                ]);
            }
        }

        $token = LabelStation::TOKEN_PREFIX.Str::random(48);

        $station = new LabelStation([
            'event_id' => $event->event_id,
            'checkpoint_id' => $checkpointId,
            'label' => trim($label),
            'token_hash' => LabelStation::hashToken($token),
            'rotate' => $rotate,
            'expires_at' => $expiresAt,
            'created_by_user_id' => $actorUserId,
        ]);
        $station->forceFill(['brand_id' => $event->brand_id])->save();

        return new IssuedLabelStation($station, $token);
    }
}
