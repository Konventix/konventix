<?php

declare(strict_types=1);

namespace Konventix\Identity\Listeners;

use Konventix\Community\Events\ProfileFieldsResetRequested;
use Konventix\Identity\Actions\ResetProfileFields;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Community's moderators ask, Identity — the owner of the columns and the
 * images — resets (#110). The `Konventix\Community\Events\` import is the
 * sanctioned exception: events are the public contract (ADR-0004). Ungated:
 * the event only comes from a Community Action that already checked the
 * brand. A person who no longer exists resets nothing.
 */
final class ApplyProfileFieldsReset
{
    public function handle(ProfileFieldsResetRequested $event): void
    {
        $user = User::query()->find($event->userId);

        if ($user === null) {
            return;
        }

        app(ActionDispatcher::class)->as(Actor::system('identity:profile-fields-reset'))
            ->dispatch(ResetProfileFields::class, $user, $event->fields, $event->brandId);
    }
}
