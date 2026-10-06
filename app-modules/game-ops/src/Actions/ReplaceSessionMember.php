<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * #285 (spec B8): a session snapshot lists its roster as user ULIDs. When
 * two accounts are merged, the closed account's id in
 * `sides.*.member_user_ids` becomes the survivor's — once per side, even
 * where the side already listed the survivor. The twin of
 * `ForgetSessionMember`; reached only from `MoveGameOpsDataOnAccountsMerged`
 * as the system actor `game-ops:account-merge`, inside the merge
 * transaction (each session's own transaction is a savepoint there).
 */
final class ReplaceSessionMember implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows, LocksSessions;

    public const CHUNK = 100;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    /**
     * @return int how many sessions changed
     */
    public function handle(string $fromUserId, string $toUserId): int
    {
        $changed = 0;

        $sessions = MatchSession::withoutBrandScope()->havingMember($fromUserId)->lazyById(self::CHUNK);

        foreach ($sessions as $found) {
            DB::transaction(function () use ($found, $fromUserId, $toUserId, &$changed): void {
                $session = $this->lockSession($found);

                $sides = array_map(static function (array $side) use ($fromUserId, $toUserId): array {
                    $side['member_user_ids'] = array_values(array_unique(array_map(
                        static fn (string $member): string => $member === $fromUserId ? $toUserId : $member,
                        $side['member_user_ids'],
                    )));

                    return $side;
                }, $session->sides);

                if ($sides !== $session->sides) {
                    $session->forceFill(['sides' => $sides])->save();
                    $changed++;
                }
            });
        }

        return $changed;
    }
}
