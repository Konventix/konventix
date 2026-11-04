<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Switches whether a label station prints on a visitor's first check-in
 * (#655, D-BDG-12). Off leaves the station online for test labels and
 * reprints. It does not reach back: a visitor checked in while it was off gets
 * no label when it is switched on again, only through a reprint.
 */
final class SetLabelStationPrintOnCheckIn implements AuthorizesRows, AuthorizingAction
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

    public function handle(LabelStation $station, bool $enabled): void
    {
        $station->forceFill(['print_on_check_in' => $enabled])->save();
    }
}
