<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Konventix\Identity\Actions\Concerns\ActsOnAccounts;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Events\AccountActionRecorded;
use Konventix\Identity\Events\UserCredentialsChanged;
use Konventix\Identity\Models\User;
use Konventix\Identity\Sessions\SessionRepository;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Ends every session of an account on the console (#800): the support case
 * "somebody else may be in this account". The person signs in again. Locking
 * an account does not do this (it takes effect at the next sign-in attempt),
 * so this is the other half of a compromise response. Announced as
 * `UserCredentialsChanged` (`other-sessions-revoked`) so the person's MCP
 * grants end with the sessions, as when the owner ends their other sessions
 * (ADR-0096). Where the installation stores no sessions that could be listed
 * nothing can be ended: the Action says so. Audited
 * (`identity.account.sessions-revoked`).
 */
final class RevokeAllUserSessions implements AuthorizesRows, AuthorizingAction
{
    use ActsOnAccounts;

    public function __construct(private readonly SessionRepository $sessions) {}

    public static function capability(): BackedEnum
    {
        return Permission::RevokeUserSessions;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $user = $arguments[0] ?? null;

        return $this->mayActOnAccounts($actor, $arguments) && $user instanceof User && $this->openAccount($user);
    }

    /**
     * @return int how many sessions were ended
     */
    public function handle(User $user): int
    {
        if (! $this->sessions->available()) {
            return 0;
        }

        $ended = count($this->sessions->activeFor($user));

        // An id no session has: every session of the account is "other".
        $this->sessions->revokeOthers($user, '');

        event(new UserCredentialsChanged((string) $user->getKey(), UserCredentialsChanged::OTHER_SESSIONS_REVOKED, now()->toIso8601String()));

        AfterCommit::dispatch(new AccountActionRecorded('identity.account.sessions-revoked', (string) $user->id, ['sessions' => $ended]));

        return $ended;
    }
}
