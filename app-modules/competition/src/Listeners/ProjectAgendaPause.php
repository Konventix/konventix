<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\Agenda\Events\AgendaItemAnnounced;
use Konventix\Agenda\Events\AgendaItemCancelled;
use Konventix\Agenda\Events\AgendaItemPublished;
use Konventix\Agenda\Events\AgendaItemRescheduled;
use Konventix\Competition\Actions\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Enums\PauseKind;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Competition\Providers\CompetitionServiceProvider;
use Konventix\Platform\Modules\ModuleGate;
use Throwable;

/**
 * A programme item flagged "pauses tournaments" becomes a board pause
 * (competition board design §8.2, D-CMP-33): a publish or reschedule with
 * the flag and both times upserts `competition_pauses` on `agenda_item_id`;
 * a cancel, a reschedule without the flag, or an unpublished announcement
 * deletes it. **Ungated** — a brand that switches Competition on later finds
 * its pauses in place (the #331 precedent). Only the follow-up (announcing
 * projected ends) asks the gate. Agenda's model is never read (ADR-0004).
 */
final class ProjectAgendaPause
{
    public function handlePublished(AgendaItemPublished $event): void
    {
        $this->project($event->agendaItemId, $event->eventId, $event->brandId, $event->title, $event->startsAt, $event->endsAt, $event->competitionPause, $event->competitionPauseFactor);
    }

    public function handleRescheduled(AgendaItemRescheduled $event): void
    {
        $this->project($event->agendaItemId, $event->eventId, $event->brandId, $event->title, $event->startsAt, $event->endsAt, $event->competitionPause, $event->competitionPauseFactor);
    }

    public function handleCancelled(AgendaItemCancelled $event): void
    {
        $this->forget($event->agendaItemId, $event->eventId, $event->brandId);
    }

    public function handleAnnounced(AgendaItemAnnounced $event): void
    {
        if (! $event->published) {
            $this->forget($event->agendaItemId, $event->eventId, $event->brandId);

            return;
        }

        $this->project($event->agendaItemId, $event->eventId, $event->brandId, $event->title, $event->startsAt, $event->endsAt, $event->competitionPause, $event->competitionPauseFactor);
    }

    private function project(
        string $itemId,
        string $eventId,
        string $brandId,
        ?string $title,
        ?string $startsAt,
        ?string $endsAt,
        ?string $flag,
        ?float $factor,
    ): void {
        $kind = $flag === null ? null : PauseKind::tryFrom($flag);

        if ($kind === null || $startsAt === null || $endsAt === null) {
            $this->forget($itemId, $eventId, $brandId);

            return;
        }

        $pause = CompetitionPause::withoutBrandScope()->where('brand_id', $brandId)->where('agenda_item_id', $itemId)->first()
            ?? new CompetitionPause(['agenda_item_id' => $itemId]);

        $pause->forceFill([
            'brand_id' => $brandId,
            'event_id' => $eventId,
            'label' => $title ?? $pause->label ?? '—',
            'starts_at' => CarbonImmutable::parse($startsAt)->utc(),
            'ends_at' => CarbonImmutable::parse($endsAt)->utc(),
            'kind' => $kind,
            'slow_factor' => $kind === PauseKind::Slow ? max(0.05, min(0.95, $factor ?? 0.3)) : null,
        ])->save();

        $this->changed($brandId, $eventId);
    }

    private function forget(string $itemId, string $eventId, string $brandId): void
    {
        $deleted = CompetitionPause::withoutBrandScope()->where('brand_id', $brandId)->where('agenda_item_id', $itemId)->delete();

        if ($deleted > 0) {
            $this->changed($brandId, $eventId);
        }
    }

    /**
     * The pause write and `BoardInputChanged` are unconditional; the
     * projection that follows them is not allowed to take Agenda's own save
     * request down with it (final review, M3). A `CompetitionTimeline`
     * failure — the shape slice 2's I3 already wraps in the tick — is
     * reported and swallowed here instead of surfacing as a 500 on the
     * programme editor, or aborting `agenda:announce-items` partway through
     * a backfill.
     */
    private function changed(string $brandId, string $eventId): void
    {
        DB::afterCommit(function () use ($brandId, $eventId): void {
            event(new BoardInputChanged($brandId, $eventId));

            try {
                if (app(ModuleGate::class)->isActiveForBrand(CompetitionServiceProvider::moduleName(), $brandId)) {
                    app(AnnounceProjectedEnd::class)->forEvent($brandId, $eventId);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
