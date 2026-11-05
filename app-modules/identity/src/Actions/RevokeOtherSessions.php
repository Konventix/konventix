<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Konventix\Identity\Actions\Concerns\ActsOnOwnAccount;
use Konventix\Identity\Events\UserCredentialsChanged;
use Konventix\Identity\Models\User;
use Konventix\Identity\Sessions\SessionRepository;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Ends every session of the account holder except the one making the
 * request (`DELETE settings/sessions`, step-5 R52).
 */
final class RevokeOtherSessions implements AuthorizesRows, AuthorizingAction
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

    public function handle(User $user, string $currentSessionId): void
    {
        $this->sessions->revokeOthers($user, $currentSessionId);

        event(new UserCredentialsChanged((string) $user->getKey(), UserCredentialsChanged::OTHER_SESSIONS_REVOKED, now()->toIso8601String()));
    }
}
