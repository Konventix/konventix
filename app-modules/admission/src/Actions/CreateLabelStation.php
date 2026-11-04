<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Actions\Concerns\FindsLanes;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\LabelStationEnrolled;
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
 * Audited as `admission.label-station.enrolled`; the token is never part of it.
 *
 * Placed on the whole event, on all lanes of a door checkpoint, or on one lane
 * (D-BDG-13); a lane implies its checkpoint. See `QueueFirstLabel` for how
 * labels are routed.
 */
final class CreateLabelStation implements AuthorizesRows, AuthorizingAction
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;
    use FindsLanes;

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
        ?string $laneId = null,
    ): IssuedLabelStation {
        if ($expiresAt->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages([
                'expiresAt' => __('The station must be valid until a moment in the future.'),
            ]);
        }

        if (! in_array($rotate, [0, 90], true)) {
            throw ValidationException::withMessages(['rotate' => __('Choose 0 or 90 degrees.')]);
        }

        [$checkpointId, $laneId] = $this->resolvePlacement($event->brand_id, $event->event_id, $checkpointId, $laneId);

        $token = LabelStation::TOKEN_PREFIX.Str::random(48);

        $station = new LabelStation([
            'event_id' => $event->event_id,
            'checkpoint_id' => $checkpointId,
            'lane_id' => $laneId,
            'label' => trim($label),
            'token_hash' => LabelStation::hashToken($token),
            'rotate' => $rotate,
            'expires_at' => $expiresAt,
            'created_by_user_id' => $actorUserId,
        ]);
        $station->forceFill(['brand_id' => $event->brand_id])->save();

        $this->announce(new LabelStationEnrolled(
            stationId: $station->id,
            eventId: $event->event_id,
            brandId: $event->brand_id,
            actorUserId: $actorUserId,
            label: $station->label,
            checkpointId: $checkpointId,
            laneId: $laneId,
            expiresAt: $expiresAt->toIso8601String(),
        ));

        return new IssuedLabelStation($station, $token);
    }
}
