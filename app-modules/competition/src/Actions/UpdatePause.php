<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\GuardsPauseWrites;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\PauseData;
use Konventix\Competition\Models\CompetitionPause;

/** Edits a hand-entered pause; an Agenda-sourced one is refused (board design §7.3). */
final class UpdatePause
{
    use GuardsPauseWrites;

    public function handle(CompetitionPause $pause, PauseData $data): CompetitionPause
    {
        return DB::transaction(function () use ($pause, $data): CompetitionPause {
            $this->guardHandEntered($pause);
            $this->guardEventStillOn($pause->brand_id, $pause->event_id);

            $pause->forceFill([
                'label' => $data->label,
                'starts_at' => $data->startsAtInstant(),
                'ends_at' => $data->endsAtInstant(),
                'kind' => $data->kind,
                'slow_factor' => $data->factor(),
            ])->save();

            $brandId = $pause->brand_id;
            $eventId = $pause->event_id;

            DB::afterCommit(static function () use ($brandId, $eventId): void {
                event(new BoardInputChanged($brandId, $eventId));
                app(AnnounceProjectedEnd::class)->forEvent($brandId, $eventId);
            });

            return $pause;
        });
    }
}
