<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\Concerns\AnnouncesEntrants;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Teams\TeamNames;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * An organizer renames a team (design §5.2, `ManageEntrants`) — the desk's
 * remedy for the name that cannot go on a stream overlay.
 *
 * Names are unique per competition (#798, D-CMP-74): the new name is checked
 * in every competition the team has an entry in, and a clash comes back as a
 * field error with a free variant ("Griffins-2") rather than a 500: the
 * organizer is told in the form they are standing in.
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
        $names = app(TeamNames::class);
        $competitions = $names->competitionsOf($team);
        $name = trim($name);

        if ($names->competitionsTaking($team->brand_id, $competitions, $name, (string) $team->getKey()) !== []) {
            throw ValidationException::withMessages([
                'name' => CompetitionEntryException::teamNameTakenSentence(
                    $name,
                    $names->suggest($team->brand_id, $competitions, $name, (string) $team->getKey()),
                ),
            ]);
        }

        $renamed = $team->forceFill(['name' => $name])->isDirty('name');
        $team->save();

        // F3d: the team's entries go by the new name in every read model
        // that labels them (Resources' seat overlay).
        if ($renamed) {
            $this->announceEntrantsOf($team);
        }

        return $team;
    }
}
