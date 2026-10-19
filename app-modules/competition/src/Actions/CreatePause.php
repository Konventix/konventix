<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\GuardsPauseWrites;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\PauseData;
use Konventix\Competition\Models\CompetitionPause;

/** Enters a pause on the board by hand (board design §4.2, §7.3). `ManageSchedule`. */
final class CreatePause
{
    use GuardsPauseWrites;

    public function handle(string $brandId, string $eventId, PauseData $data): CompetitionPause
    {
        return DB::transaction(function () use ($brandId, $eventId, $data): CompetitionPause {
            $this->guardEventStillOn($brandId, $eventId);

            $pause = new CompetitionPause([
                'event_id' => $eventId,
                'label' => $data->label,
                'starts_at' => $data->startsAtInstant(),
                'ends_at' => $data->endsAtInstant(),
                'kind' => $data->kind,
                'slow_factor' => $data->factor(),
            ]);
            $pause->forceFill(['brand_id' => $brandId])->save();

            DB::afterCommit(static function () use ($brandId, $eventId): void {
                event(new BoardInputChanged($brandId, $eventId));
                app(AnnounceProjectedEnd::class)->forEvent($brandId, $eventId);
            });

            return $pause;
        });
    }
}
