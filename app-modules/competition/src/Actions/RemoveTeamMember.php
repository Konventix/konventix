<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\MaintainsTeamRoster;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * An organizer takes somebody off a team (design §5.2, `ManageEntrants`).
 *
 * Captaincy rotates if the removed person held it, and the team's entries are
 * rechecked for completeness — a five-player roster that loses one is
 * `incomplete` again and lands back in §5.4's prompt, which is exactly where
 * the organizer wants it.
 *
 * Reached through the dispatcher (ADR-0015 step 4); the capability and the console row rule are `capability()` and `authorize()`.
 */
final class RemoveTeamMember implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use MaintainsTeamRoster;

    public static function capability(): BackedEnum
    {
        return Permission::ManageEntrants;
    }

    /**
     * The console row rule (ADR-0015 step 4, §5.1): every row's brand inside
     * the console scope with Competition on (`ChecksConsoleBrand`); a system
     * actor passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(CompetitionTeam $team, string $userId): void
    {
        DB::transaction(function () use ($team, $userId): void {
            $this->removeRosterMember($team, $userId);
        });
    }
}
