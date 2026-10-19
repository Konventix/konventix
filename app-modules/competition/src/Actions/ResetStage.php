<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\ClearsTheDraw;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Takes a drawn stage back to undrawn (design §7.5): "`ResetStage` deletes
 * the stage's matches, slots and connections and clears `generated_at`, so a
 * desk that spots a wrong seeding fixes it instead of living with it."
 *
 * The desk's reset button. Allowed until the first recorded result, the line
 * D-CMP-20 draws for every redraw (`ClearsTheDraw`), and only while signup is
 * closed and play has not started: §4 says `Running` **requires** a generated
 * stage, so a running competition is redrawn in one step
 * (`RegenerateBracket`), never emptied (`GuardsCompetitionLifecycle`).
 *
 * **Seeds are not touched** — a desk that resets to fix one team's place
 * drags that one team, not all sixteen again.
 */
final class ResetStage implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use ClearsTheDraw;
    use GuardsCompetitionLifecycle;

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
            $this->guardDrawMayBeEmptied($stage->competition_id);

            $cleared = $this->clearDraw($stage);

            $competition = Competition::withoutBrandScope()->findOrFail($stage->competition_id);

            DB::afterCommit(static function () use ($competition): void {
                event(new BoardInputChanged($competition->brand_id, $competition->event_id));
                app(AnnounceProjectedEnd::class)->handle($competition);
            });

            return $cleared;
        });
    }
}
