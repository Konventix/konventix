<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The organizer closes a leaderboard (board design §9.3): its standings are
 * computed a last time, `closed_at` is stamped, and the stage counts as
 * done — the next stage's draw opens and the board shows the block finished.
 * No further score entry is taken (`SubmitScoreEntry` refuses a closed
 * stage). Closing twice changes nothing. `ManageSchedule`.
 */
final class CloseLeaderboardStage implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use GuardsCompetitionLifecycle;

    public function __construct(
        private readonly CalculateStandings $standings,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageSchedule;
    }

    /**
     * The console row rule (ADR-0015 step 4, §5.1): every row's brand inside
     * the console scope with Competition on (`ChecksConsoleBrand`); a system
     * actor passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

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

            $competition = Competition::withoutBrandScope()->findOrFail($locked->competition_id);

            DB::afterCommit(static function () use ($competition): void {
                event(new BoardInputChanged($competition->brand_id, $competition->event_id));
                app(AnnounceProjectedEnd::class)->handle($competition);
            });

            return $locked;
        });
    }
}
