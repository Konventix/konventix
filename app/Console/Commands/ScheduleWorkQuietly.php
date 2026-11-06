<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\ScheduleWorkCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ProcessUtils;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The framework's schedule:work, with one difference: the child
 * `schedule:run` is started with --quiet. The parent streams the child's
 * stdout and stderr through one writer, so the "Running [...]" task line,
 * written without a newline until the task ends, glues itself to whatever
 * JSON record a task's failure writes to stderr in the meantime, and the
 * record is no longer a record (ADR-0059). Structured schedule.task records
 * from ObservabilityServiceProvider replace the console lines.
 *
 * Registered as `konventix:schedule-work` (#270): under the framework's
 * name the deferred ArtisanServiceProvider's `schedule:work` won in the
 * image, so the chart's scheduler role calls this name explicitly.
 */
final class ScheduleWorkQuietly extends ScheduleWorkCommand
{
    /** @var string */
    protected $signature = 'konventix:schedule-work
        {--run-output-file= : The file to direct <info>schedule:run</info> output to}
        {--whisper : Do not output message indicating that no jobs were ready to run}';

    /** @var string */
    protected $description = 'Start the schedule worker with a quiet schedule:run child (ADR-0059)';

    public function handle(): int
    {
        $this->components->info(
            'Running scheduled tasks quietly.',
            $this->getLaravel()->environment('local') ? OutputInterface::VERBOSITY_NORMAL : OutputInterface::VERBOSITY_VERBOSE,
        );

        $this->clearStaleLocks();

        $this->listenForSignals();

        return (int) $this->work(self::scheduleRunCommand(
            whisper: (bool) $this->option('whisper'),
            runOutputFile: $this->option('run-output-file'),
        ));
    }

    /**
     * Drops every `withoutOverlapping()` mutex left behind by a hard kill
     * (OOM, node loss, grace period over), which SIGTERM never leaves (#712).
     * Safe only because the chart runs exactly one scheduler pod with the
     * `Recreate` strategy: no other scheduler can be mid-run while this one
     * starts, so any lock found here is stale. Do not call this from a second
     * scheduler replica.
     */
    public function clearStaleLocks(): void
    {
        Artisan::call('schedule:clear-cache');
    }

    public static function scheduleRunCommand(bool $whisper, ?string $runOutputFile): string
    {
        $command = Application::formatCommandString('schedule:run').' --quiet';

        if ($whisper) {
            $command .= ' --whisper';
        }

        if ($runOutputFile !== null && $runOutputFile !== '') {
            $command .= ' >> '.ProcessUtils::escapeArgument($runOutputFile).' 2>&1';
        }

        return $command;
    }
}
