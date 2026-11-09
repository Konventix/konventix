<?php

declare(strict_types=1);

namespace Konventix\Compliance\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Compliance\Retention\CountsRetention;
use Konventix\Compliance\Retention\PendingRetentionSignals;
use Konventix\Compliance\Retention\RetentionCategoryRegistry;
use Konventix\Compliance\Support\OperatorBrandSlugs;

/**
 * The report an operator reads before switching a retention rule on (#699):
 * per registered category, what the rule would remove right now, counted per
 * brand. It deletes nothing, emits nothing and prints no name or address, only
 * counts.
 *
 * A category with no rule is shown with the period the retention table
 * proposes (or `--months`), so the operator sees the effect of a rule before
 * it exists. A rule that exists is shown with its own period and state: an
 * inactive rule is reported too, because "what would switching it on do" is
 * the question this command answers.
 *
 * What the owning module counts is its own query behind `CountsRetention`;
 * Compliance reads no foreign table (ADR-0004).
 */
final class ReportRetentionCommand extends Command
{
    protected $signature = 'compliance:retention-report
        {--category= : Only this data category}
        {--months= : Count with this period instead of the rule\'s or the proposed one}';

    protected $description = 'Dry-run report: how many rows each retention category would remove, per brand. Deletes nothing.';

    public function handle(RetentionCategoryRegistry $registry, PendingRetentionSignals $signals, OperatorBrandSlugs $brands): int
    {
        $only = $this->option('category');
        $override = $this->option('months') === null ? null : (int) $this->option('months');

        if ($override !== null && $override < 1) {
            $this->components->error('--months must be a positive number of months.');

            return self::FAILURE;
        }

        $rows = [];

        foreach ($registry->all() as $category => $clockStart) {
            if (is_string($only) && $only !== '' && $only !== $category) {
                continue;
            }

            $counterClass = $registry->counterOf($category);

            if ($counterClass === null) {
                $rows[] = [$category, '-', '-', '-', '-', 'no counter'];

                continue;
            }

            /** @var CountsRetention $counter */
            $counter = app($counterClass);

            $rules = RetentionRule::query()->where('data_category', $category)->get();

            // One line per rule; with no rule, one line with the proposal.
            $subjects = $rules->isEmpty()
                ? [['none', null, $override ?? $registry->proposedMonthsOf($category)]]
                : $rules->map(fn (RetentionRule $rule): array => [
                    $rule->active ? 'active' : 'inactive',
                    $rule->brand_id,
                    $override ?? $rule->retention_months,
                ])->all();

            foreach ($subjects as [$state, $ruleBrandId, $months]) {
                if ($months === null) {
                    $rows[] = [$category, $state, '-', '-', '-', 'no period proposed, pass --months'];

                    continue;
                }

                $perBrand = [];
                $cutoff = null;

                foreach ($signals->for('dry-run', $ruleBrandId, $category, $months, $clockStart) as $signal) {
                    $cutoff = $signal->eventId === null ? Carbon::parse($signal->cutoffAt)->toDateString() : 'per event';

                    foreach ($counter->countFor($signal) as $brandId => $count) {
                        $perBrand[$brandId] = ($perBrand[$brandId] ?? 0) + $count;
                    }
                }

                $slugs = $brands->slugsOf(array_map(strval(...), array_keys($perBrand)));

                if ($perBrand === []) {
                    $rows[] = [$category, $state, (string) $months, $cutoff ?? 'nothing elapsed', '-', '0'];

                    continue;
                }

                ksort($perBrand);

                foreach ($perBrand as $brandId => $count) {
                    $rows[] = [$category, $state, (string) $months, $cutoff ?? '-', $slugs[$brandId] ?? (string) $brandId, (string) $count];
                }
            }
        }

        $this->table(['Category', 'Rule', 'Months', 'Cutoff', 'Brand', 'Would remove'], $rows);
        $this->line('Nothing was changed. Counts only; no names, addresses or mails are read out.');

        return self::SUCCESS;
    }
}
