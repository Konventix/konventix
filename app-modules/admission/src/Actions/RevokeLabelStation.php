<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Konventix\Admission\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Actions\Concerns\NamesTheActingUser;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\LabelStationRevoked;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Revokes a label station (#655): its next request answers 401. A timestamp,
 * not a delete, so its jobs stay attributable. Idempotent.
 */
final class RevokeLabelStation implements AuthorizesRows, AuthorizingAction
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;
    use NamesTheActingUser;

    public static function capability(): BackedEnum
    {
        return Permission::ManageCheckpoints;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(LabelStation $station): void
    {
        if ($station->isRevoked()) {
            return;
        }

        $station->forceFill(['revoked_at' => now()])->save();

        $this->announce(new LabelStationRevoked(
            stationId: $station->id,
            eventId: $station->event_id,
            brandId: $station->brand_id,
            actorUserId: $this->actingUserId(),
            label: $station->label,
        ));
    }
}
