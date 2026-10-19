<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Illuminate\Console\Command;
use Konventix\Competition\Actions\EnsureStagePlan;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Gives every stage that predates `competition_stage_plans` its plan row
 * (board design §4.1). Post-rollout step of #362 (docs/operations.md);
 * safe to re-run — a stage that has a row is skipped.
 */
final class BackfillStagePlansCommand extends Command
{
    protected $signature = 'competition:board-backfill-plans';

    protected $description = 'Create the competition board\'s plan row for every stage that has none';

    public function handle(ActionDispatcher $dispatcher): int
    {
        $created = 0;

        Stage::withoutBrandScope()
            ->whereNotIn('id', StagePlan::withoutBrandScope()->select('stage_id'))
            ->lazyById()
            ->each(function (Stage $stage) use ($dispatcher, &$created): void {
                $dispatcher->as(Actor::system('competition:backfill-stage-plans'))->dispatch(EnsureStagePlan::class, $stage);
                $created++;
            });

        $this->components->info("Created {$created} stage plan(s).");

        return self::SUCCESS;
    }
}
