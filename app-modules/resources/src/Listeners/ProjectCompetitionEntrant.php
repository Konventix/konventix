<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Events\EntrantAnnounced;
use Konventix\Competition\Events\EntrantCheckedIn;
use Konventix\Competition\Events\EntrantRegistered;
use Konventix\Competition\Events\EntrantUpdated;
use Konventix\Competition\Events\EntrantWithdrawn;
use Konventix\Resources\Models\ResourceCompetitionEntrant;
use LogicException;

/**
 * Keeps Resources' copy of every competition entry (F3d, D-RES-05,
 * ADR-0004): who is on which team, under which name, and where the entry
 * stands — what the organiser's plan view puts on a seat. Fed by
 * Competition's contract events only; this module never reads Competition's
 * tables.
 *
 * **One row per entry, found by the entry's id alone** — the row's primary
 * key, so the lookup is exactly the unique key (the F5c lesson, #589: a
 * projection that looked its row up by more columns than its unique index
 * inserted a second row when the same event was announced again under
 * another brand). The payload's brand is the writer's say and wins. A rival
 * writer that inserts between the read and the write is met by the unique
 * violation, inside a savepoint so a surrounding transaction survives it, and
 * the row it left is updated instead.
 *
 * **Every event restates what it knows and carries its instant**, so the
 * events converge in any order: a fact older than the row's `fact_at` is
 * dropped, the same event twice writes nothing the second time, and one of
 * the same second is taken in the order it arrives (Competition's instants
 * are whole seconds). A withdrawn or disqualified entry stays so — Competition
 * never reinstates one — against anything but another final word or the
 * backfill's restatement (`EntrantAnnounced`, read from Competition's own
 * rows). A payload without the team's name (an `EntrantRegistered` built
 * before it carried one) leaves the name as it was.
 *
 * Ungated, like every read-model projector here: a brand that switches
 * Resources on mid-event finds its entries already in place.
 * `competition:announce-entrants` backfills entries made before the table.
 */
final class ProjectCompetitionEntrant
{
    public function handleRegistered(EntrantRegistered $event): void
    {
        $facts = [
            'competition_id' => $event->competitionId,
            'event_id' => $event->eventId,
            'team_id' => $event->competitionTeamId,
            'member_user_ids' => $event->memberUserIds,
            'state' => $event->state,
        ];

        if ($event->teamName !== null) {
            $facts['team_name'] = $event->teamName;
        }

        $this->project($event->entrantId, $event->brandId, $event->registeredAt, $facts);
    }

    public function handleUpdated(EntrantUpdated $event): void
    {
        $this->project($event->entrantId, $event->brandId, $event->at, [
            'competition_id' => $event->competitionId,
            'event_id' => $event->eventId,
            'team_id' => $event->competitionTeamId,
            'team_name' => $event->teamName,
            'member_user_ids' => $event->memberUserIds,
            'state' => $event->state,
        ]);
    }

    public function handleCheckedIn(EntrantCheckedIn $event): void
    {
        $this->project($event->entrantId, $event->brandId, $event->checkedInAt, [
            'competition_id' => $event->competitionId,
            'event_id' => $event->eventId,
            'team_id' => $event->competitionTeamId,
            'member_user_ids' => $event->memberUserIds,
            'state' => ResourceCompetitionEntrant::STATE_CHECKED_IN,
        ]);
    }

    public function handleWithdrawn(EntrantWithdrawn $event): void
    {
        $this->project($event->entrantId, $event->brandId, $event->withdrawnAt, [
            'competition_id' => $event->competitionId,
            'event_id' => $event->eventId,
            'team_id' => $event->competitionTeamId,
            'member_user_ids' => $event->memberUserIds,
            'state' => $event->finalState,
        ]);
    }

    public function handleAnnounced(EntrantAnnounced $event): void
    {
        $this->project($event->entrantId, $event->brandId, $event->at, [
            'competition_id' => $event->competitionId,
            'event_id' => $event->eventId,
            'team_id' => $event->competitionTeamId,
            'team_name' => $event->teamName,
            'member_user_ids' => $event->memberUserIds,
            'state' => $event->state,
        ], restatement: true);
    }

    /**
     * @param  array{competition_id: string, event_id: string, team_id: string, member_user_ids: list<string>, state: string, team_name?: string}  $facts
     */
    private function project(string $entrantId, string $brandId, string $at, array $facts, bool $restatement = false): void
    {
        $instant = CarbonImmutable::parse($at);
        $row = $this->rowOf($entrantId);

        if ($row !== null && ! $this->supersedes($row, $instant, $facts['state'], $restatement)) {
            return;
        }

        $row ??= new ResourceCompetitionEntrant(['id' => $entrantId]);
        $this->apply($row, $brandId, $instant, $facts);

        if ($row->exists && ! $row->isDirty()) {
            return;
        }

        try {
            DB::transaction(static fn (): bool => $row->save());
        } catch (UniqueConstraintViolationException) {
            $raced = $this->rowOf($entrantId) ?? throw new LogicException("Competition entry [{$entrantId}] vanished after a unique violation.");

            if (! $this->supersedes($raced, $instant, $facts['state'], $restatement)) {
                return;
            }

            $this->apply($raced, $brandId, $instant, $facts);
            $raced->save();
        }
    }

    private function rowOf(string $entrantId): ?ResourceCompetitionEntrant
    {
        return ResourceCompetitionEntrant::withoutBrandScope()->find($entrantId);
    }

    /** Whether a fact of `$instant` saying `$state` may overwrite what the row holds. */
    private function supersedes(ResourceCompetitionEntrant $row, CarbonImmutable $instant, string $state, bool $restatement): bool
    {
        if ($instant->lessThan($row->fact_at)) {
            return false;
        }

        return $restatement || ! $row->hasLeft() || ResourceCompetitionEntrant::isFinalState($state);
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function apply(ResourceCompetitionEntrant $row, string $brandId, CarbonImmutable $instant, array $facts): void
    {
        $row->fill($facts);

        // A redelivery of the same instant must not count as a change.
        if (! $row->exists || ! $instant->equalTo($row->fact_at)) {
            $row->fact_at = $instant;
        }

        $row->forceFill(['brand_id' => $brandId]);
    }
}
