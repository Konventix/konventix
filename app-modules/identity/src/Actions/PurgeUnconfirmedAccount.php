<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Accounts\UnconfirmedAccounts;
use Konventix\Identity\Events\UnconfirmedAccountExpired;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Starts the removal of one account that never confirmed its address and
 * holds nothing (#771, D-BOT-05). It does not delete anything itself: it
 * raises `UnconfirmedAccountExpired`, and Compliance opens the normal subject
 * deletion for the account, so every module's own erasure runs and the
 * account becomes the usual tombstone. Never a raw delete.
 *
 * The candidate is checked again here, in the same call: the list the command
 * built may be minutes old, and a person who confirmed, signed in or bought
 * something in between keeps the account. Only the cleanup's named system
 * actor may run it; a person deletes their own account through the privacy
 * page instead.
 *
 * Audited as `identity.account.unconfirmed-purged`, naming the rule and the
 * age, by the event; the request writes its own `compliance.deletion.dispatched`.
 */
final class PurgeUnconfirmedAccount implements AuthorizesRows, AuthorizingAction
{
    public const string ACTOR = 'identity:unconfirmed-cleanup';

    public const string RULE = 'unconfirmed-account-cleanup';

    public function __construct(private readonly UnconfirmedAccounts $accounts) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    /**
     * @return bool false when the account no longer qualifies
     */
    public function __invoke(User $user, int $days): bool
    {
        if (! $this->accounts->isCandidate($user, $days) || $this->accounts->keepReasons($user) !== []) {
            return false;
        }

        DB::transaction(function () use ($user, $days): void {
            AfterCommit::dispatch(new UnconfirmedAccountExpired((string) $user->getKey(), self::RULE, $days));
        });

        return true;
    }
}
