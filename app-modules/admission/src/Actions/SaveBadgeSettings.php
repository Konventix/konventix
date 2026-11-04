<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Labels\BadgeFieldSelection;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeSetting;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * The holder chooses what their label shows (#655, D-BDG-03). Only the
 * admission's own holder may: the label carries their personal data, so a
 * buyer who merely manages the ticket does not decide it. A revoked ticket
 * takes no settings. The row remembers the holder, so a new holder starts
 * from the defaults again.
 */
final class SaveBadgeSettings implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $admission = $arguments[0] ?? $arguments['admission'] ?? null;

        return $actor->type === ActorType::User
            && $admission instanceof Admission
            && $admission->holder_user_id === $actor->id
            && $admission->state !== AdmissionState::Revoked;
    }

    public function handle(Admission $admission, BadgeFieldSelection $selection): BadgeSetting
    {
        /** @var string $holder */
        $holder = $admission->holder_user_id;

        $setting = BadgeSetting::withoutBrandScope()->where('admission_id', $admission->id)->first() ?? new BadgeSetting;
        $setting->fill(['admission_id' => $admission->id, 'holder_user_id' => $holder, 'fields' => $selection->toArray()]);
        $setting->forceFill(['brand_id' => $admission->brand_id])->save();

        return $setting;
    }
}
