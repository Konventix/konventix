<?php

declare(strict_types=1);

namespace Konventix\Community\Listeners;

use Carbon\CarbonImmutable;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Community\Rooms\RoomResolver;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Events\MatchScheduled;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * A match's room follows the match (spec A3.4). Announced → the room exists
 * before anybody opens it, and a room whose match had ended is marked open
 * again (a voided match replayed, a retracted one re-announced). Finished
 * or cancelled → `subject_closed_at`, once, from the event's own instant.
 *
 * `subject_closed_at` is display and broadcast state only (controller
 * ruling, 0.21.0): the room stays readable and `MatchRoomSubject::canWrite()`
 * refuses lines from the match's own state (D-CHT-03); `closed_at` stays
 * the event's retention clock. Every write is `forceFill()->save()` on the
 * model — slice 3's `Room` observer turns the change into `room.closed` /
 * `room.reopened` — and nothing here broadcasts. Gated on `community` for
 * the match's brand (ADR-0003); an end never creates a room.
 */
final class FollowMatchRoomState
{
    public function handleScheduled(MatchScheduled $event): void
    {
        if (! $this->active($event->brandId)) {
            return;
        }

        rescue(function () use ($event): void {
            $room = app(RoomResolver::class)->ensure(RoomSubjectKind::MatchRoom, $event->matchId, $event->brandId);

            if ($room !== null && $room->subject_closed_at !== null) {
                $room->forceFill(['subject_closed_at' => null])->save();
            }
        });
    }

    public function handleFinished(MatchFinished $event): void
    {
        $this->markEnded($event->brandId, $event->matchId, $event->finishedAt);
    }

    public function handleCancelled(MatchCancelled $event): void
    {
        $this->markEnded($event->brandId, $event->matchId, $event->cancelledAt);
    }

    private function markEnded(string $brandId, string $matchId, string $at): void
    {
        if (! $this->active($brandId)) {
            return;
        }

        // Runs inside the after-commit callback of the transition it follows:
        // a failure here is reported, never thrown at that transition or at
        // the listeners behind this one.
        rescue(function () use ($brandId, $matchId, $at): void {
            $room = app(RoomResolver::class)->find(RoomSubjectKind::MatchRoom, $matchId, $brandId);

            // Idempotent: a redelivery must not move the instant.
            if ($room === null || $room->subject_closed_at !== null) {
                return;
            }

            $room->forceFill(['subject_closed_at' => CarbonImmutable::parse($at)->utc()])->save();
        });
    }

    private function active(string $brandId): bool
    {
        return app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), $brandId);
    }
}
