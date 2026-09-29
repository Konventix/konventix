<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\Stage;

/**
 * The organizer closes a leaderboard (board design §9.3): its standings are
 * computed a last time, `closed_at` is stamped, and the stage counts as
 * done — the next stage's draw opens and the board shows the block finished.
 * No further score entry is taken (`SubmitScoreEntry` refuses a closed
 * stage). Closing twice changes nothing. `ManageSchedule`.
 */
final class CloseLeaderboardStage
{
    use GuardsCompetitionLifecycle;

    public function __construct(
        private readonly CalculateStandings $standings,
    ) {}

    public function handle(Stage $stage): Stage
    {
        return DB::transaction(function () use ($stage): Stage {
            $this->guardStillBeingPlayed($stage->competition_id);

            /** @var Stage $locked */
            $locked = Stage::withoutBrandScope()->whereKey($stage->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isLeaderboard()) {
                throw ResultSubmissionException::notALeaderboard($locked->id, $locked->format);
            }

            if ($locked->closed_at !== null) {
                return $locked;
            }

            $this->standings->handle($locked);
            $locked->forceFill(['closed_at' => now()])->save();

            return $locked;
        });
    }
}
