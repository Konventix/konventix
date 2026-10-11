<?php

declare(strict_types=1);

namespace Konventix\Competition\Desk;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Konventix\Competition\Data\DeskInboxData;
use Konventix\Competition\Data\DeskInboxRoomData;
use Konventix\Competition\Data\DeskServerResultData;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Enums\ReportSource;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Platform\Rooms\RoomActivity;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * The desk inbox's list (spec A7.2): Competition owns the page and knows
 * its rooms — the competition room, and a match room for every match whose
 * two slots hold an entrant (spec A3.2) — and asks Community for their
 * activity through Platform's `RoomActivity`, never reading Community's
 * tables. One ask per room kind, however many matches there are. Runs on
 * the admin host: every query escapes the brand scope and names the
 * competition's brand, one query per table (ADR-0029).
 *
 * The caller (`DeskInboxController`) has checked that this console user
 * may moderate the competition's rooms; the activity answer is not
 * filtered again (`RoomActivity`).
 */
final class DeskInbox
{
    /** live → scheduled → pending → finished → cancelled. */
    private const array STATE_ORDER = ['live' => 0, 'scheduled' => 1, 'pending' => 2, 'finished' => 3, 'cancelled' => 4];

    public function __construct(
        private readonly RoomActivity $activity,
    ) {}

    public function for(Competition $competition, string $viewerId): DeskInboxData
    {
        $brandId = $competition->brand_id;
        $competitionId = (string) $competition->getKey();

        /** @var Collection<int, CompetitionMatch> $matches */
        $matches = CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('competition_id', $competitionId)
            ->get();

        $slots = MatchSlot::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('competition_match_id', $matches->pluck('id'))
            ->whereNotNull('entrant_id')
            ->orderBy('position')
            ->get()
            ->groupBy('competition_match_id');

        $matches = $matches
            ->filter(fn (CompetitionMatch $match): bool => ($slots->get($match->id)?->count() ?? 0) >= 2)
            ->sort(fn (CompetitionMatch $x, CompetitionMatch $y): int => [self::STATE_ORDER[$x->state->value], $x->round, $x->position]
                <=> [self::STATE_ORDER[$y->state->value], $y->round, $y->position])
            ->values();

        $teamOf = Entrant::withoutBrandScope()->where('brand_id', $brandId)->where('competition_id', $competitionId)->pluck('competition_team_id', 'id');
        $teamNames = CompetitionTeam::withoutBrandScope()->where('brand_id', $brandId)->whereIn('id', $teamOf->values()->unique())->pluck('name', 'id');

        // A result is the desk's to work only while its match is still open
        // (as on the desk page): a leftover report of a cancelled match is not.
        $open = $matches->filter(static fn (CompetitionMatch $match): bool => in_array($match->state, [MatchState::Scheduled, MatchState::Live], true));

        $serverResults = $open->isEmpty() ? collect() : MatchResultReport::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('competition_match_id', $open->pluck('id'))
            ->where('source', ReportSource::GameServer->value)
            ->whereNull('superseded_at')
            ->whereNotNull('escalated_at')
            ->get()
            ->keyBy('competition_match_id');

        $competitionActivity = $this->activity->summaries(RoomSubjectKind::Competition, $brandId, [$competitionId], $viewerId)[$competitionId] ?? null;
        $matchActivity = $matches->isEmpty() ? [] : $this->activity->summaries(
            RoomSubjectKind::MatchRoom,
            $brandId,
            array_values($matches->pluck('id')->map(strval(...))->all()),
            $viewerId,
        );

        $rooms = [DeskInboxRoomData::ofCompetition($competition, $competitionActivity)];

        foreach ($matches as $match) {
            $names = array_values(($slots->get($match->id) ?? new Collection)
                ->map(fn (MatchSlot $slot): string => (string) ($teamNames[$teamOf[$slot->entrant_id] ?? ''] ?? '—'))
                ->all());

            /** @var MatchResultReport|null $report */
            $report = $serverResults->get($match->id);

            $rooms[] = DeskInboxRoomData::ofMatch(
                $match,
                $names,
                $matchActivity[$match->id] ?? null,
                $report === null ? null : new DeskServerResultData(
                    matchId: $match->id,
                    reportId: $report->id,
                    bracket: $match->bracket,
                    round: $match->round,
                    position: $match->position,
                    scores: $report->normalisedScores(),
                    reportedAt: $report->created_at?->toIso8601String() ?? '',
                    escalatedAt: $report->escalated_at?->toIso8601String() ?? '',
                    sides: $names,
                    disputed: $match->isDisputed(),
                    winnerName: $report->winner_entrant_id === null ? null : (string) ($teamNames[$teamOf[$report->winner_entrant_id] ?? ''] ?? '—'),
                ),
            );
        }

        return new DeskInboxData(
            competitionId: $competitionId,
            name: $competition->name,
            rooms: $rooms,
            canRecord: Gate::allows(Permission::RecordResults->value),
            canOpenDesk: Gate::any([
                Permission::CheckInEntrants->value,
                Permission::RecordResults->value,
                Permission::CorrectResults->value,
                Permission::ManageSchedule->value,
            ]),
        );
    }
}
