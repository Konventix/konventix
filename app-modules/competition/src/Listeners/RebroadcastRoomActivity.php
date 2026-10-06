<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Konventix\Community\Events\RoomActivityPinged;
use Konventix\Competition\Desk\Events\DeskRoomChanged;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Platform\Modules\ModuleGate;

/**
 * Community's "room X changed" to the desk of the competition the room
 * belongs to (spec A7.2): a competition room is its competition, a match
 * room its match's. Gated on `competition`; a subject this module does not
 * know, or one of another brand, is ignored. Carries ids only.
 */
final class RebroadcastRoomActivity
{
    public function handle(RoomActivityPinged $event): void
    {
        if (! app(ModuleGate::class)->isActiveForBrand('competition', $event->brandId)) {
            return;
        }

        $competitionId = match ($event->kind) {
            'competition' => Competition::withoutBrandScope()->where('brand_id', $event->brandId)->whereKey($event->subjectId)->value('id'),
            'match' => CompetitionMatch::withoutBrandScope()->where('brand_id', $event->brandId)->whereKey($event->subjectId)->value('competition_id'),
            default => null,
        };

        if (! is_string($competitionId)) {
            return;
        }

        event(new DeskRoomChanged($competitionId, $event->roomId, $event->kind, $event->subjectId, $event->at));
    }
}
