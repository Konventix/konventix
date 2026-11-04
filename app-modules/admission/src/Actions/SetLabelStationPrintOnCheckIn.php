<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Konventix\Admission\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Actions\Concerns\NamesTheActingUser;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\LabelStationPrintOnCheckInChanged;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Switches whether a label station prints on a visitor's first check-in
 * (#655, D-BDG-12). Off leaves the station online for test labels and
 * reprints. A real change is audited
 * (`admission.label-station.print-on-check-in-changed`). It does not reach back: a visitor checked in while it was off gets
 * no label when it is switched on again, only through a reprint.
 */
final class SetLabelStationPrintOnCheckIn implements AuthorizesRows, AuthorizingAction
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

    public function handle(LabelStation $station, bool $enabled): void
    {
        $changed = $station->print_on_check_in !== $enabled;

        $station->forceFill(['print_on_check_in' => $enabled])->save();

        if (! $changed) {
            return;
        }

        $this->announce(new LabelStationPrintOnCheckInChanged(
            stationId: $station->id,
            eventId: $station->event_id,
            brandId: $station->brand_id,
            actorUserId: $this->actingUserId(),
            label: $station->label,
            enabled: $enabled,
        ));
    }
}
