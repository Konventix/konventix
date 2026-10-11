<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Actions\Concerns\LocksSessions;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Accounts\AccountMergeReport;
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
    public function handle(string $fromUserId, string $toUserId, ?AccountMergeReport $report = null): int
    {
        $changed = 0;

        $sessions = MatchSession::withoutBrandScope()->havingMember($fromUserId)->lazyById(self::CHUNK);

        foreach ($sessions as $found) {
            DB::transaction(function () use ($found, $fromUserId, $toUserId, $report, &$changed): void {
                $session = $this->lockSession($found);

                // A snapshot that is not the documented shape (a side without
                // a roster list, a non-string member) is left as it is: one
                // malformed row must not abort an account merge (#432).
                $stored = $session->getAttribute('sides');
                $sides = array_map(static function (mixed $side) use ($fromUserId, $toUserId, $report): mixed {
                    if (! is_array($side) || ! is_array($side['member_user_ids'] ?? null)) {
                        // Left as it is, but not silently: the closed id may
                        // still sit in the snapshot.
                        if ($report !== null && str_contains((string) json_encode($side), $fromUserId)) {
                            $report->conflict('game-ops', 'Match roster with a malformed side', 'The roster snapshot was not in the expected shape and still names the closed account; it was left unchanged.');
                        }

                        return $side;
                    }

                    // Strict de-duplication: a loose compare could merge
                    // distinct values (`'1e1'` and `'10'`).
                    $members = [];

                    foreach ($side['member_user_ids'] as $member) {
                        $member = $member === $fromUserId ? $toUserId : $member;

                        if (! in_array($member, $members, true)) {
                            $members[] = $member;
                        }
                    }

                    $side['member_user_ids'] = $members;

                    return $side;
                }, is_array($stored) ? $stored : []);

                if ($sides !== $stored) {
                    $session->forceFill(['sides' => $sides])->save();
                    $changed++;
                }
            });
        }

        return $changed;
    }
}
