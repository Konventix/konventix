<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Events\CompetitionAnnounced;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Events\CompetitionCreated;
use Konventix\Competition\Events\CompetitionDetailsChanged;
use Konventix\Competition\Events\CompetitionFinished;
use Konventix\Competition\Events\CompetitionPublished;
use Konventix\Competition\Events\CompetitionStarted;
use Konventix\Competition\Events\CompetitionUnpublished;
use Konventix\Resources\Models\ResourceCompetition;
use LogicException;

/**
 * Keeps Resources' copy of every competition (F3d, D-RES-05, ADR-0004): its
 * name and where its lifecycle stands, which turns an entry's state into
 * "playing", "finished" or "cancelled" on the organiser's plan view. Fed by
 * Competition's contract events only.
 *
 * The same rules as `ProjectCompetitionEntrant`: one row per competition,
 * found by the competition's id alone (the primary key, the unique key —
 * #589); the payload's brand wins; a rival insert is met by the unique
 * violation in a savepoint and updated instead; a fact older than the row's
 * `fact_at` is dropped and the same event twice writes nothing. A finished or
 * cancelled competition stays so against anything but another closing word
 * or the backfill's restatement. `CompetitionAnnounced` carries no instant —
 * it restates the competition as it is when the command runs, so it counts as
 * now. Signup opening and closing are not followed: the plan view reads a
 * competition before its start as "the field is forming" either way.
 *
 * Ungated; `competition:announce-competitions` backfills it.
 */
final class ProjectCompetition
{
    public function handleCreated(CompetitionCreated $event): void
    {
        $this->project($event->competitionId, $event->brandId, $event->at, [
            'event_id' => $event->eventId,
            'name' => $event->name,
            'status' => $event->status,
        ]);
    }

    public function handlePublished(CompetitionPublished $event): void
    {
        $this->project($event->competitionId, $event->brandId, $event->at, [
            'event_id' => $event->eventId,
            'name' => $event->name,
            'status' => $event->status,
        ]);
    }

    public function handleDetailsChanged(CompetitionDetailsChanged $event): void
    {
        $this->project($event->competitionId, $event->brandId, $event->at, [
            'event_id' => $event->eventId,
            'name' => $event->name,
            'status' => $event->status,
        ]);
    }

    public function handleUnpublished(CompetitionUnpublished $event): void
    {
        $this->project($event->competitionId, $event->brandId, $event->unpublishedAt, [
            'event_id' => $event->eventId,
            'status' => 'draft',
        ]);
    }

    public function handleStarted(CompetitionStarted $event): void
    {
        $this->project($event->competitionId, $event->brandId, $event->at, [
            'event_id' => $event->eventId,
            'status' => $event->status,
        ]);
    }

    public function handleFinished(CompetitionFinished $event): void
    {
        $this->project($event->competitionId, $event->brandId, $event->at, [
            'event_id' => $event->eventId,
            'status' => $event->status,
        ]);
    }

    public function handleCancelled(CompetitionCancelled $event): void
    {
        $this->project($event->competitionId, $event->brandId, $event->at, [
            'event_id' => $event->eventId,
            'status' => $event->status,
        ]);
    }

    public function handleAnnounced(CompetitionAnnounced $event): void
    {
        $this->project($event->competitionId, $event->brandId, now()->toIso8601String(), [
            'event_id' => $event->eventId,
            'name' => $event->name,
            'status' => $event->status,
        ], restatement: true);
    }

    /**
     * @param  array{event_id: string, status: string, name?: string}  $facts
     */
    private function project(string $competitionId, string $brandId, string $at, array $facts, bool $restatement = false): void
    {
        $instant = CarbonImmutable::parse($at);
        $row = $this->rowOf($competitionId);

        if ($row !== null && ! $this->supersedes($row, $instant, $facts['status'], $restatement)) {
            return;
        }

        $row ??= new ResourceCompetition(['id' => $competitionId]);
        $this->apply($row, $brandId, $instant, $facts);

        if ($row->exists && ! $row->isDirty()) {
            return;
        }

        try {
            DB::transaction(static fn (): bool => $row->save());
        } catch (UniqueConstraintViolationException) {
            $raced = $this->rowOf($competitionId) ?? throw new LogicException("Competition [{$competitionId}] vanished after a unique violation.");

            if (! $this->supersedes($raced, $instant, $facts['status'], $restatement)) {
                return;
            }

            $this->apply($raced, $brandId, $instant, $facts);
            $raced->save();
        }
    }

    private function rowOf(string $competitionId): ?ResourceCompetition
    {
        return ResourceCompetition::withoutBrandScope()->find($competitionId);
    }

    private function supersedes(ResourceCompetition $row, CarbonImmutable $instant, string $status, bool $restatement): bool
    {
        if ($instant->lessThan($row->fact_at)) {
            return false;
        }

        return $restatement
            || ! $row->isClosed()
            || in_array($status, [ResourceCompetition::STATUS_FINISHED, ResourceCompetition::STATUS_CANCELLED], true);
    }

    /**
     * @param  array<string, string>  $facts
     */
    private function apply(ResourceCompetition $row, string $brandId, CarbonImmutable $instant, array $facts): void
    {
        $row->fill($facts);

        if (! $row->exists || ! $instant->equalTo($row->fact_at)) {
            $row->fact_at = $instant;
        }

        $row->forceFill(['brand_id' => $brandId]);
    }
}
