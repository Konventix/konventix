<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\NotifiesRosterMembers;
use Konventix\Competition\Data\SignupReminderData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EventSummary;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Brands\BrandTimezones;
use Konventix\Platform\Operators\OperatorDateTimeFormat;

/**
 * "Signup closes soon" (D-CMP-43): a day before `signup_closes_at`, the people
 * who can still change what the organizer finds at close are told.
 *
 * - **The captain of every incomplete team** (`competition.signup-closing-team`):
 *   the entry holds a slot but is short, and §5.4 hands the decision to the
 *   organizer the moment signup ends.
 * - **Everyone on the interested list who plays for no team of the
 *   competition** (`competition.signup-closing-interest`): they said they would
 *   play and have not found a team. A person on a roster is not asked again
 *   (the join retired their interest row; the roster check also covers a row
 *   an organizer's move left behind).
 *
 * **Once per competition, hence once per recipient.** The reminder is a
 * sweep, not an event, so the one thing it writes is
 * `competitions.signup_reminder_sent_at`, set under the competition's row lock
 * (the one every lifecycle Action takes) before a single mail is queued: two
 * overlapping runs, or a run and a console click, cannot both send. An
 * organizer who moves the close afterwards does not re-arm it; the people
 * were told the date that stood at the time. A competition whose window is
 * already inside the 24 hours when it is published is reminded on the next
 * run, and the mail names the date rather than "tomorrow".
 *
 * Due means: `Published` (signup is derived from the window there), the
 * window open now, a close that is still ahead and at most 24 hours away.
 * Nothing is sent for a competition that is already closed.
 *
 * The mails leave after the commit and only where the brand has `competition`
 * on (`notifyRosterAfterCommit()`); a failed send is logged and never undoes
 * the stamp, because a reminder is a courtesy and must not be retried into a
 * second mail.
 *
 * An inner Action (ADR-0015 step 4, R22): the scheduler's tick dispatches it
 * as the system actor `competition:signup-clock`; no person may dispatch it
 * (`SystemOnly`).
 */
final class RemindSignupClosing implements AuthorizesRows, AuthorizingAction
{
    use NotifiesRosterMembers;
    use SystemOnly;

    /** How long before the close the reminder goes out. */
    public const int LEAD_HOURS = 24;

    public function __construct(
        private readonly OperatorDateTimeFormat $dates,
        private readonly BrandTimezones $timezones,
    ) {}

    /**
     * @return int how many people were sent a reminder (0 when the
     *             competition was not due, or had nobody to tell)
     */
    public function handle(Competition $competition, ?CarbonInterface $now = null): int
    {
        $now ??= now();

        return DB::transaction(function () use ($competition, $now): int {
            Competition::withoutBrandScope()->whereKey($competition->getKey())->lockForUpdate()->firstOrFail();
            $competition->refresh();

            if (! self::isDue($competition, $now)) {
                return 0;
            }

            $competition->forceFill(['signup_reminder_sent_at' => $now])->save();

            $closesAt = $this->closesAtText($competition);
            $url = $this->competitionUrl($competition->brand_id, $competition);
            $told = [];

            foreach ($this->incompleteTeams($competition) as $row) {
                $this->notifyRosterAfterCommit(
                    [$row['captainId']],
                    $competition->brand_id,
                    'competition.signup-closing-team',
                    new SignupReminderData(
                        competitionName: $competition->name,
                        closesAt: $closesAt,
                        teamName: $row['teamName'],
                        missingPlayers: $row['missing'],
                        url: $url,
                    ),
                );

                $told[$row['captainId']] = true;
            }

            foreach ($this->interestedWithoutATeam($competition) as $userId) {
                if (isset($told[$userId])) {
                    continue;
                }

                $this->notifyRosterAfterCommit(
                    [$userId],
                    $competition->brand_id,
                    'competition.signup-closing-interest',
                    new SignupReminderData(
                        competitionName: $competition->name,
                        closesAt: $closesAt,
                        url: $url,
                    ),
                );

                $told[$userId] = true;
            }

            return count($told);
        });
    }

    /**
     * Whether the reminder is owed now: not sent yet, signup open, and the
     * close inside the next `LEAD_HOURS`. The tick narrows in SQL to a
     * superset and asks this again under the lock.
     */
    public static function isDue(Competition $competition, CarbonInterface $now): bool
    {
        if ($competition->status !== CompetitionStatus::Published
            || $competition->signup_reminder_sent_at !== null
            || $competition->signup_closes_at === null) {
            return false;
        }

        return $competition->signupIsOpen($now)
            && $competition->signup_closes_at->lessThanOrEqualTo($now->copy()->addHours(self::LEAD_HOURS));
    }

    /**
     * The captains of the competition's incomplete teams, with the team and
     * the places still open. A team with nobody on it has no captain to tell.
     *
     * @return list<array{captainId: string, teamName: string, missing: int}>
     */
    private function incompleteTeams(Competition $competition): array
    {
        /** @var Discipline|null $discipline */
        $discipline = Discipline::withoutBrandScope()->whereKey($competition->discipline_id)->first();
        $teamSize = max(1, $discipline->team_size ?? 1);

        $teamIds = Entrant::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->where('state', EntrantState::Incomplete->value)
            ->pluck('competition_team_id');

        $rows = [];

        foreach (CompetitionTeam::withoutBrandScope()->whereIn('id', $teamIds)->orderBy('created_at')->orderBy('id')->get() as $team) {
            $captain = $team->captain();

            if ($captain === null) {
                continue;
            }

            $rows[] = [
                'captainId' => (string) $captain->user_id,
                'teamName' => $team->name,
                'missing' => max(1, $teamSize - count($team->memberUserIds())),
            ];
        }

        return $rows;
    }

    /**
     * The interested list, oldest first, without anybody who already plays
     * for a team holding a slot in this competition.
     *
     * @return list<string>
     */
    private function interestedWithoutATeam(Competition $competition): array
    {
        $onARoster = CompetitionTeamMember::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('competition_team_id', Entrant::withoutBrandScope()
                ->where('brand_id', $competition->brand_id)
                ->where('competition_id', $competition->getKey())
                ->whereIn('state', Entrant::slotHoldingStates())
                ->select('competition_team_id'))
            ->pluck('user_id')
            ->map(strval(...))
            ->all();

        return array_values(CompetitionInterest::forCompetition($competition->brand_id, (string) $competition->getKey())
            ->pluck('user_id')
            ->map(strval(...))
            ->reject(fn (string $userId): bool => in_array($userId, $onARoster, true))
            ->unique()
            ->all());
    }

    /**
     * The close on the event's wall clock with the zone named, in the
     * operator's date format: the event's own zone where Competition knows it
     * (ADR-0027), else the brand's.
     */
    private function closesAtText(Competition $competition): string
    {
        $zone = EventSummary::withoutBrandScope()
            ->forBrand($competition->brand_id)
            ->where('event_id', $competition->event_id)
            ->value('timezone');
        $zone = is_string($zone) && $zone !== '' ? $zone : $this->timezones->for($competition->brand_id);

        /** @var CarbonInterface $closes */
        $closes = $competition->signup_closes_at;

        return $this->dates->dateTime($closes, $zone).' '.$closes->copy()->setTimezone($zone)->format('T');
    }
}
