<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\Concerns\AnnouncesEntrants;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * An organizer renames a team (design §5.2, `ManageEntrants`) — the desk's
 * remedy for the name that cannot go on a stream overlay.
 *
 * Names are unique per brand and event (`competition_teams_brand_id_event_id_name_unique`),
 * and the clash comes back as a field error rather than a 500: the organizer
 * typed a name another team at this event already holds, which is something
 * to be told in the form they are standing in.
 *
 * Reached through the dispatcher (ADR-0015 step 4); the capability and the console row rule are `capability()` and `authorize()`.
 */
final class RenameTeam implements AuthorizesRows, AuthorizingAction
{
    use AnnouncesEntrants;
    use ChecksConsoleBrand;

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

    public function handle(CompetitionTeam $team, string $name): CompetitionTeam
    {
        try {
            $renamed = $team->forceFill(['name' => $name])->isDirty('name');
            $team->save();

            // F3d: the team's entries go by the new name in every read model
            // that labels them (Resources' seat overlay).
            if ($renamed) {
                $this->announceEntrantsOf($team);
            }
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'competition_teams_brand_id_event_id_name_unique')) {
                throw ValidationException::withMessages([
                    'name' => __('Another team at this event already uses that name.'),
                ]);
            }

            throw $e;
        }

        return $team;
    }
}
