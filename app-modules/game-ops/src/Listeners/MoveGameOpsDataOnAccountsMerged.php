<?php

declare(strict_types=1);

namespace Konventix\GameOps\Listeners;

use Konventix\GameOps\Actions\ReplaceSessionMember;
use Konventix\GameOps\Models\PlayerGameAccount;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * #285 (spec B8): a person's game accounts and their place in session
 * rosters follow an account merge. Ungated — the player-account
 * projection is a fact about the person, not about whether a brand runs
 * GameOps. Replaces `ProjectPlayerAccount::handleAccountsMerged` with the
 * same rule (a provider the survivor already has wins; the closed
 * account's row goes) plus the report and the roster snapshots.
 */
final class MoveGameOpsDataOnAccountsMerged
{
    private const string MODULE = 'game-ops';

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);
        $from = $event->mergedUserId;
        $to = $event->survivingUserId;

        $survivorProviders = PlayerGameAccount::query()->where('user_id', $to)->pluck('provider')->all();

        $dropped = PlayerGameAccount::query()
            ->where('user_id', $from)
            ->whereIn('provider', $survivorProviders)
            ->delete();

        for ($i = 0; $i < $dropped; $i++) {
            $report->conflict(self::MODULE, 'Game account for the same platform', "Kept the surviving account's entry; the closed account's duplicate was removed.");
        }

        $report->record(self::MODULE, 'Game accounts', PlayerGameAccount::query()->where('user_id', $from)->update(['user_id' => $to]));

        $report->record(self::MODULE, 'Match rosters', (int) app(ActionDispatcher::class)
            ->as(Actor::system('game-ops:account-merge'))
            ->dispatch(ReplaceSessionMember::class, $from, $to, $report));
    }
}
