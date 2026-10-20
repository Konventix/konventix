<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Konventix\Identity\Actions\Concerns\ActsOnOwnAccount;
use Konventix\Identity\Models\User;
use Konventix\Identity\Sessions\SessionRepository;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Ends one of the account holder's sessions (`DELETE settings/sessions/
 * {session}`, step-5 R52). The repository only ever touches sessions of the
 * user it is handed, so a foreign session id is a no-op, as today.
 */
final class RevokeSession implements AuthorizesRows, AuthorizingAction
{
    use ActsOnOwnAccount;

    public function __construct(private readonly SessionRepository $sessions) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isOwnAccount($actor, $arguments);
    }

    public function handle(User $user, string $sessionId): void
    {
        $this->sessions->revoke($user, $sessionId);
    }
}
