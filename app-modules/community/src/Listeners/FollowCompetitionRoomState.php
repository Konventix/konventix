<?php

declare(strict_types=1);

namespace Konventix\Community\Listeners;

use Carbon\CarbonImmutable;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Community\Rooms\RoomResolver;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Events\CompetitionFinished;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * A competition's room learns that the competition ended (controller
 * ruling, 0.21.0): `subject_closed_at`, once, display and broadcast state
 * only — `CompetitionRoomSubject::canWrite()` keeps refusing lines on its
 * own. Both ends are terminal, so nothing reopens it. Same write rules as
 * `FollowMatchRoomState`.
 */
final class FollowCompetitionRoomState
{
    public function handleFinished(CompetitionFinished $event): void
    {
        $this->markEnded($event->brandId, $event->competitionId, $event->at);
    }

    public function handleCancelled(CompetitionCancelled $event): void
    {
        $this->markEnded($event->brandId, $event->competitionId, $event->at);
    }

    private function markEnded(string $brandId, string $competitionId, string $at): void
    {
        if (! app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), $brandId)) {
            return;
        }

        // Runs inside the after-commit callback of the transition it follows:
        // reported, never thrown at that transition or the listeners behind.
        rescue(function () use ($brandId, $competitionId, $at): void {
            $room = app(RoomResolver::class)->find(RoomSubjectKind::Competition, $competitionId, $brandId);

            if ($room === null || $room->subject_closed_at !== null) {
                return;
            }

            $room->forceFill(['subject_closed_at' => CarbonImmutable::parse($at)->utc()])->save();
        });
    }
}
