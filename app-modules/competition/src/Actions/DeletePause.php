<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\GuardsPauseWrites;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Models\CompetitionPause;

/** Deletes a hand-entered pause; an Agenda-sourced one is refused (board design §7.3). */
final class DeletePause
{
    use GuardsPauseWrites;

    public function handle(CompetitionPause $pause): void
    {
        DB::transaction(function () use ($pause): void {
            $this->guardHandEntered($pause);
            $this->guardEventStillOn($pause->brand_id, $pause->event_id);

            $brandId = $pause->brand_id;
            $eventId = $pause->event_id;

            $pause->delete();

            DB::afterCommit(static function () use ($brandId, $eventId): void {
                event(new BoardInputChanged($brandId, $eventId));
                app(AnnounceProjectedEnd::class)->forEvent($brandId, $eventId);
            });
        });
    }
}
