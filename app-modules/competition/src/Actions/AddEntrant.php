<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\MaintainsTeamRoster;
use Konventix\Competition\Actions\Concerns\NotifiesRosterMembers;
use Konventix\Competition\Actions\Concerns\RecordsPlanning;
use Konventix\Competition\Actions\Concerns\RegistersEntrants;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\EntrantNoticeData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Seeding\SwissLateEntry;
use Konventix\Competition\Teams\TeamNames;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * An organizer creates an entry for a person (#680, `ManageEntrants`): the
 * desk's version of "enter a team", for the player who stands in front of it
 * with a ticket and no account habit, and the only way to put somebody into a
 * solo or F1 tournament, where `AddTeamMember` has no team to add them to.
 *
 * **A shortcut past the window, not past the eligibility** (as `AddTeamMember`
 * is one past the code). Every rule of `EnterCompetition` holds because it is
 * the same code (`RegistersEntrants`, `MaintainsTeamRoster`): a ticket in the
 * person's own name (D-CMP-40), one live entry per competition (D-CMP-48), the
 * linked account where the discipline requires one (§5.6), the ticket lock
 * (D-CMP-37, D-CMP-39), the participant limit and the announcement the board,
 * Agenda and Resources follow. The window is the one thing that differs: the
 * desk may add while the competition is `Published` — before the window
 * opens, inside it, or after it ran out — and while its signup is closed
 * (D-CMP-42's "after the close only the organizer adds"), as long as no stage
 * is drawn. A draft, a running, finished or cancelled competition refuses,
 * and so does a drawn bracket. A full field refuses exactly as self-service
 * does (D-CMP-38: no waiting list); an organizer who wants one more raises
 * the limit first.
 *
 * **One more door: a running Swiss stage** (#793, D-CMP-64). While the
 * stage's "late entry until round N" allows it, the desk may add a single
 * player to the running competition: they join the stage's field from the next
 * unpaired round (`SwissLateEntry`) and the rounds before are missed rounds.
 * Past N, with late entry off, or for a team, it refuses with the reason.
 * The same door is open from the draw on, before the competition is started
 * (#797, D-CMP-73).
 *
 * **Shape of the entry.** A solo tournament gets a team of one with the
 * person as captain, as self-service creates it (D-CMP-13); the entry stands
 * at once. A team tournament gets a new team the person captains, named by the
 * organizer because a captain's own form asks for one; it is `incomplete`
 * until its roster fills (§5.4), by "Add a player" or the invite code. The
 * solo name may stay empty and is then the person's handle, which is what the
 * showcase seed does too — a team's name is public (D-CMP-50), so never the
 * real name. A name another entry of this competition already uses comes back as a field error on `name` (#798).
 *
 * **The person is told** (`competition.entry-confirmed`, after the commit):
 * nobody ends up in a tournament without knowing. Unlike self-service this is
 * sent for an incomplete team too, because the captain did not ask for it.
 *
 * Audited as `competition.entry-created`, subject the entrant, naming the
 * organizer as the ambient actor; a refusal leaves no entry, no notice and no
 * audit row.
 *
 * Dry-run safe (#687): the notice is sent in `DB::afterCommit` (dropped with a
 * rolled-back transaction) through Messaging, whose mail a dry run fakes too,
 * and the announcement follows the commit as well, so `?dryRun=true` enters and
 * tells nobody.
 *
 * Reached through the dispatcher (ADR-0015 step 4); the capability and the console row rule are `capability()` and `authorize()`.
 */
final class AddEntrant implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use MaintainsTeamRoster;
    use NotifiesRosterMembers;
    use RecordsPlanning;
    use RegistersEntrants;

    public static function capability(): BackedEnum
    {
        return Permission::ManageEntrants;
    }

    /**
     * The console row rule (ADR-0015 step 4, §5.1): the competition's brand
     * inside the console scope with Competition on (`ChecksConsoleBrand`); a
     * system actor passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /**
     * @param  string|null  $teamName  what the team is called; empty for a solo contest means the person's handle
     */
    public function handle(Competition $competition, string $userId, ?string $teamName = null): Entrant
    {
        return DB::transaction(function () use ($competition, $userId, $teamName): Entrant {
            // Under the row lock the draw Actions take too, so a draw cannot
            // land between the check below and the entry.
            /** @var Competition $locked */
            $locked = Competition::withoutBrandScope()->whereKey($competition->getKey())->lockForUpdate()->firstOrFail();

            $lateStage = $this->lateEntryStage($locked);

            if ($lateStage === null) {
                if (! in_array($locked->status, [CompetitionStatus::Published, CompetitionStatus::SignupClosed], true)) {
                    throw CompetitionEntryException::entryNotOpenToTheDesk((string) $locked->getKey(), $locked->status->value);
                }

                $drawn = Stage::withoutBrandScope()
                    ->where('brand_id', $locked->brand_id)
                    ->where('competition_id', $locked->getKey())
                    ->whereNotNull('generated_at')
                    ->exists();

                if ($drawn) {
                    throw CompetitionEntryException::bracketAlreadyDrawn((string) $locked->getKey());
                }
            }

            $teamSize = $this->teamSizeFor($locked);

            if ($lateStage !== null && $teamSize > 1) {
                // A team enters `incomplete` and fills up later; the field of
                // a running stage cannot hold a roster that may never play.
                throw CompetitionEntryException::lateEntryRefused(
                    (string) $locked->getKey(),
                    __('Late entry into a running stage is for single players; a team has to be entered before the draw.'),
                );
            }

            // The name first, so the clash is a field error with a free
            // variant (#798, D-CMP-74): unique within this competition only.
            $name = $this->nameFor($teamName, $teamSize, $userId);
            $names = app(TeamNames::class);

            if ($names->isTaken($locked->brand_id, (string) $locked->getKey(), $name)) {
                throw ValidationException::withMessages([
                    'name' => CompetitionEntryException::teamNameTakenSentence(
                        $name,
                        $names->suggest($locked->brand_id, [(string) $locked->getKey()], $name),
                    ),
                ]);
            }

            // The same founding as the player's own "Start team": the ticket
            // gate, the invite code and the captain. Rolled back with everything else if the entry refuses.
            $team = app(CreateTeam::class)->handle(
                $locked->brand_id,
                $locked->event_id,
                $name,
                $userId,
            );

            $entrant = $this->registerEntrant($locked, $team, [$userId]);

            $joinsFromRound = $lateStage === null ? null : app(SwissLateEntry::class)->admit($lateStage, $entrant);

            if ($lateStage !== null) {
                // The table carries the latecomer from this moment, with the missed rounds scored.
                app(CalculateStandings::class)->handle($lateStage->refresh());
            }

            $this->recordPlanning('competition.entry-created', (string) $entrant->getKey(), $locked->brand_id, [
                'competition_id' => (string) $locked->getKey(),
                'competition_team_id' => (string) $team->getKey(),
                'user_id' => $userId,
                'state' => $entrant->state->value,
                ...($joinsFromRound === null ? [] : ['late_entry_from_round' => $joinsFromRound]),
            ]);

            if ($joinsFromRound !== null) {
                // The field changed under a running board: the end is projected again.
                DB::afterCommit(static function () use ($locked): void {
                    event(new BoardInputChanged($locked->brand_id, $locked->event_id));
                    app(AnnounceProjectedEnd::class)->handle($locked);
                });
            }

            $this->notifyRosterAfterCommit(
                [$userId],
                $locked->brand_id,
                'competition.entry-confirmed',
                new EntrantNoticeData(
                    competitionName: $locked->name,
                    teamName: $team->name,
                    detail: $entrant->state === EntrantState::Registered
                        ? 'The organizers signed you up for this tournament.'
                        : 'The organizers signed you up for this tournament as captain of a new team. Your team is not complete yet: add your players with its invite code.',
                    url: $this->competitionUrl($locked->brand_id, $locked),
                ),
            );

            return $entrant;
        });
    }

    /**
     * The Swiss stage this entry joins late, or null for an entry before the
     * draw. A running competition is only ever open to a late entry: the
     * refusal names the rule that stops it (#793, D-CMP-64). So is a Swiss
     * first stage that is drawn while the competition is not started yet
     * (`SignupClosed`, #797, D-CMP-73): the person joins from the next
     * unpaired round exactly as in a running one. Without late entry that case
     * keeps the old rule, with a message that names both ways out.
     */
    private function lateEntryStage(Competition $competition): ?Stage
    {
        $running = $competition->status === CompetitionStatus::Running;

        if (! $running && $competition->status !== CompetitionStatus::SignupClosed) {
            return null;
        }

        $late = app(SwissLateEntry::class);
        $stage = $late->stageOf($competition);

        if ($stage === null) {
            if ($running) {
                throw CompetitionEntryException::entryNotOpenToTheDesk((string) $competition->getKey(), $competition->status->value);
            }

            return null;
        }

        $refusal = $late->refusal($stage);

        if ($refusal === null) {
            return $stage;
        }

        if (! $running && SwissLateEntry::untilRound($stage) === null) {
            throw CompetitionEntryException::bracketAlreadyDrawn((string) $competition->getKey(), swiss: true);
        }

        throw CompetitionEntryException::lateEntryRefused((string) $competition->getKey(), $refusal);
    }

    /**
     * The organizer's name, else — for a team of one only — the handle. A team
     * has no sensible default; a person without a handle (erased, or not
     * projected yet) has none either, and a real name must not become a public
     * team name (D-CMP-50).
     */
    private function nameFor(?string $typed, int $teamSize, string $userId): string
    {
        $typed = trim((string) $typed);

        if ($typed !== '') {
            return $typed;
        }

        $handle = $teamSize === 1 ? (ParticipantProfile::usernamesFor([$userId])[$userId] ?? null) : null;

        if ($handle === null) {
            throw ValidationException::withMessages([
                'name' => $teamSize === 1
                    ? __('This person has no handle to name the entry after. Type a name.')
                    : __('Give the new team a name.'),
            ]);
        }

        return $handle;
    }
}
