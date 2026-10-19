<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\ChecksParticipant;
use Konventix\Competition\Actions\Concerns\ReadsArguments;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use RuntimeException;

/**
 * A new invite code for a team (design §5.2). The captain's own remedy when
 * the old one ends up in a public channel, and an organizer's when the
 * captain has gone home.
 *
 * Who may ask is `authorize()`'s (ADR-0015 step 4, R24): the captain, or the
 * console with `ManageEntrants`. This Action only guarantees that the team
 * comes out with a code nobody else in the brand holds.
 *
 * Uniqueness is the index's job, not a read-then-write check: two people
 * clicking "new code" at the same moment is exactly the race such a check
 * loses. A collision is retried, because the alternative — telling somebody
 * their new code could not be issued — is nonsense for an event with a
 * thirty-two-character alphabet and eight places.
 */
final class RegenerateInviteCode implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use ChecksParticipant;
    use ReadsArguments;

    private const int MAX_ATTEMPTS = 10;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * R24: an organizer holding `manage-entrants` on the console, or the
     * team's captain on the team's brand host (§5.2). A member is refused.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $team = $this->argument($arguments, 0, 'team');

        if (! $team instanceof CompetitionTeam) {
            return false;
        }

        if ($actor->can(Permission::ManageEntrants) && $this->mayActOnBrand($actor, $team->brand_id)) {
            return true;
        }

        return $this->onRequestBrand($team->brand_id) && $this->captainOf($actor, $team);
    }

    public function handle(CompetitionTeam $team): string
    {
        return DB::transaction(function () use ($team): string {
            for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
                $code = CompetitionTeam::generateInviteCode();

                try {
                    $team->forceFill(['invite_code' => $code])->save();

                    return $code;
                } catch (QueryException $e) {
                    if (! str_contains($e->getMessage(), 'invite_code')) {
                        throw $e;
                    }
                }
            }

            throw new RuntimeException(sprintf(
                'Could not find a free invite code for team [%s] in %d attempts.',
                $team->getKey(),
                self::MAX_ATTEMPTS,
            ));
        });
    }
}
