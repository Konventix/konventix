<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Konventix\Identity\Actions\Concerns\ActsOnOwnAccount;
use Konventix\Identity\Models\Passkey;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Laravel\Passkeys\Actions\DeletePasskey;

/**
 * Removes one of the account holder's passkeys (step-5 R52) through the
 * package's own action. The controller found the passkey through
 * `MyPasskeysQuery` (a stranger's id is a 404 there); the rule here refuses
 * a direct call with somebody else's passkey too.
 */
final class RemovePasskey implements AuthorizesRows, AuthorizingAction
{
    use ActsOnOwnAccount;

    public function __construct(private readonly DeletePasskey $delete) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $passkey = $arguments[1] ?? null;

        return $this->isOwnAccount($actor, $arguments)
            && $passkey instanceof Passkey
            && (string) $passkey->user_id === (string) ($arguments[0] instanceof User ? $arguments[0]->getKey() : '');
    }

    public function handle(User $user, Passkey $passkey): void
    {
        ($this->delete)($user, $passkey);
    }
}
