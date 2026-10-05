<?php

declare(strict_types=1);

namespace Konventix\Community\Listeners;

use Konventix\Community\Actions\RecordSystemLine;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Community\Rooms\RoomResolver;
use Konventix\Competition\Events\MatchHistoryRecorded;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * Competition's timeline into the match room (spec A3.4): one system line
 * per entry, keyed `history:<entryId>` so a redelivery writes nothing.
 * Gated on `community` for the event's brand (ADR-0003); a match whose
 * module says it has no room (a bye, an empty slot) gets no line.
 *
 * Runs after the commit of the write it mirrors, so a failure here must
 * not surface as an error of that write: reported and swallowed.
 */
final class RecordMatchTimeline
{
    public function handle(MatchHistoryRecorded $event): void
    {
        if (! app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), $event->brandId)) {
            return;
        }

        rescue(function () use ($event): void {
            $room = app(RoomResolver::class)->ensure(RoomSubjectKind::MatchRoom, $event->matchId, $event->brandId);

            if ($room === null) {
                return;
            }

            app(ActionDispatcher::class)
                ->as(Actor::system('community:match-timeline'))
                ->dispatch(RecordSystemLine::class, $room, $event->kind, $event->params, 'history:'.$event->entryId);
        });
    }
}
