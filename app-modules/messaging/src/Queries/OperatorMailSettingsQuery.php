<?php

declare(strict_types=1);

namespace Konventix\Messaging\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\OperatorMailSetting;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The operator's mail settings row (#562 §8.3): for a system actor and an
 * operator user in a resolved console scope, nothing for anyone else —
 * fail-closed, so a brand admin holding the capability reads no row.
 *
 * @implements Query<OperatorMailSetting>
 */
final class OperatorMailSettingsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageSenderIdentity;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $rows = OperatorMailSetting::query();

        if ($actor->type === ActorType::System) {
            return $rows;
        }

        $scope = app(ConsoleScope::class);

        return $scope->isResolved() && $scope->isOperatorUser() ? $rows : $rows->whereRaw('1 = 0');
    }
}
