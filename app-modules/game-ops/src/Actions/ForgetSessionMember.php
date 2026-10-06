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
 * GDPR (spec §4.3, ADR-0004): a session snapshot lists its roster as user
 * ULIDs. When the person is erased or anonymised, the id leaves every
 * session's `sides.*.member_user_ids`. The session itself, its sides and its
 * result stay: they describe a match, not the person. Reached from Identity's
 * `UserAnonymized` and from the GDPR handler's deletion, both as a system
 * actor (a person never calls it: the argument is not a brand).
 */
final class ForgetSessionMember implements AuthorizesRows, AuthorizingAction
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
    public function handle(string $userId): int
    {
        $changed = 0;

        // Keyset pagination: the callback shrinks the result set, and offset
        // pages (`each()`) would skip the rows that slide into a passed page.
        $sessions = MatchSession::withoutBrandScope()->havingMember($userId)->lazyById(self::CHUNK);

        foreach ($sessions as $found) {
            DB::transaction(function () use ($found, $userId, &$changed): void {
                $session = $this->lockSession($found);

                $sides = array_map(static function (array $side) use ($userId): array {
                    $side['member_user_ids'] = array_values(array_filter(
                        $side['member_user_ids'],
                        static fn (string $member): bool => $member !== $userId,
                    ));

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
