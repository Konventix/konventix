<?php

declare(strict_types=1);

namespace Konventix\GameOps\Listeners;

use Konventix\GameOps\Actions\ForgetSessionMember;
use Konventix\Identity\Events\UserAnonymized;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Session snapshots hold the roster as user ULIDs (spec §4.3). Ungated, like
 * `ForgetPlayerAccounts`: a tombstone is a fact about the person, not about
 * whether a brand runs GameOps.
 */
final class ForgetSessionMembers
{
    public function handle(UserAnonymized $event): void
    {
        app(ActionDispatcher::class)->as(Actor::system('game-ops:user-anonymized'))->dispatch(ForgetSessionMember::class, $event->userId);
    }
}
