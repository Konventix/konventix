<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Actions\Concerns\ActsOnOwnAccount;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * The account holder deletes their account (`DELETE settings/profile`,
 * step-5 R52). The password confirmation is `ProfileDeleteRequest`'s; the
 * logout and the session invalidation stay HTTP work in the controller,
 * which logs out first and then dispatches as the person.
 */
final class DeleteOwnAccount implements AuthorizesRows, AuthorizingAction
{
    use ActsOnOwnAccount;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isOwnAccount($actor, $arguments);
    }

    public function handle(User $user): void
    {
        DB::transaction(fn () => $user->delete());
    }
}
