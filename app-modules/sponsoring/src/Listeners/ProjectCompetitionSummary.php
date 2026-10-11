<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Listeners;

use Konventix\Competition\Events\CompetitionAnnounced;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Events\CompetitionCreated;
use Konventix\Competition\Events\CompetitionDetailsChanged;
use Konventix\Competition\Events\CompetitionFinished;
use Konventix\Competition\Events\CompetitionPublished;
use Konventix\Competition\Events\CompetitionStarted;
use Konventix\Competition\Events\CompetitionUnpublished;
use Konventix\Sponsoring\Models\CompetitionSummary;

/**
 * Sponsoring's copy of every competition (competition sponsors and prizes
 * design §3), upserted from Competition's contract events. Not gated, like
 * the event read model: a brand that switches Sponsoring on later finds its
 * competitions already here. `competition:announce-competitions` backfills
 * it (`handleAnnounced`).
 *
 * `withoutBrandScope()` and the payload's brand: a contract event is
 * consumed wherever it was fired — a console request on the admin host, a
 * command — so the brand never comes from ambient context (ADR-0010).
 */
final class ProjectCompetitionSummary
{
    public function handleCreated(CompetitionCreated $event): void
    {
        $this->project($event->brandId, $event->competitionId, $event->eventId, name: $event->name, status: $event->status);
    }

    /** The backfill: every competition, drafts included, whatever `announced` says. */
    public function handleAnnounced(CompetitionAnnounced $event): void
    {
        $this->project($event->brandId, $event->competitionId, $event->eventId, name: $event->name, status: $event->status);
    }

    public function handleDetailsChanged(CompetitionDetailsChanged $event): void
    {
        $this->project($event->brandId, $event->competitionId, $event->eventId, name: $event->name, status: $event->status);
    }

    public function handlePublished(CompetitionPublished $event): void
    {
        $this->project($event->brandId, $event->competitionId, $event->eventId, name: $event->name, status: $event->status);
    }

    /** `Published → Draft`; the event carries no status because it is always `draft`. */
    public function handleUnpublished(CompetitionUnpublished $event): void
    {
        $this->project($event->brandId, $event->competitionId, $event->eventId, status: 'draft');
    }

    public function handleStarted(CompetitionStarted $event): void
    {
        $this->project($event->brandId, $event->competitionId, $event->eventId, status: $event->status);
    }

    public function handleFinished(CompetitionFinished $event): void
    {
        $this->project($event->brandId, $event->competitionId, $event->eventId, status: $event->status);
    }

    public function handleCancelled(CompetitionCancelled $event): void
    {
        $this->project($event->brandId, $event->competitionId, $event->eventId, status: $event->status);
    }

    /**
     * A status-only event about a competition this read model never heard of
     * creates nothing: a row needs a name, and the backfill brings it.
     */
    private function project(string $brandId, string $competitionId, string $eventId, ?string $name = null, ?string $status = null): void
    {
        $summary = CompetitionSummary::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('competition_id', $competitionId)
            ->first();

        if ($summary === null) {
            if ($name === null || $status === null) {
                return;
            }

            $summary = new CompetitionSummary(['competition_id' => $competitionId]);
        }

        $summary->forceFill(array_filter([
            'brand_id' => $brandId,
            'event_id' => $eventId,
            'name' => $name,
            'status' => $status,
        ], static fn (mixed $value): bool => $value !== null))->save();
    }
}
