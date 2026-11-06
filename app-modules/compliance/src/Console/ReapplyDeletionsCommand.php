<?php

declare(strict_types=1);

namespace Konventix\Compliance\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Models\DataSubjectRequest;
use Throwable;

/**
 * After a restore, erase again the people who had already been erased (#700).
 *
 * Backups outlive deletions (monthly ones four months, yearly ones two
 * years, `config/backup.php`), so a database brought back from one holds
 * people the operator promised to forget. The fulfilled deletion requests
 * are the record of that promise; this runs their handlers again.
 *
 * It deliberately does **not** dispatch `RunSubjectDeletion`. That job is
 * idempotent in what it deletes but not in what it touches: it moves the
 * request back to `in_progress`, rewrites `closed_at` and every module's
 * `responded_at`, and fires `UserDeletionCompleted`. A re-run must leave the
 * record of the original fulfilment as it was, so the handlers are called
 * directly — the same `GdprHandler::delete()` the job calls, which is where
 * the idempotence is guaranteed (SPEC "The line to hold") — and nothing is
 * written to the request, no response row is touched, no event leaves here.
 * No mail either: the acknowledgement went out when the request was opened,
 * and the address it would go to is gone.
 *
 * The requests must outlive the data they erase. A database restored as a
 * whole carries only the requests of its own moment, so the ones fulfilled
 * after that moment have to be brought back from the live database first;
 * `docs/restore.md` has the step.
 */
final class ReapplyDeletionsCommand extends Command
{
    protected $signature = 'compliance:reapply-deletions
        {--since= : Re-run deletion requests fulfilled on or after this date (e.g. the date of the backup)}
        {--dry-run : List the requests that would be re-run without running them}';

    protected $description = 'Re-run fulfilled deletion requests after a restore, without touching the requests themselves or sending anything.';

    public function handle(GdprHandlerRegistry $registry): int
    {
        $since = $this->option('since');

        if (! is_string($since) || $since === '') {
            $this->error('Give the date to start from, e.g. --since=2026-10-01 (the date of the backup that was restored).');

            return self::INVALID;
        }

        try {
            $from = Carbon::parse($since);
        } catch (Throwable) {
            $this->error("Cannot read '{$since}' as a date.");

            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        $failures = 0;
        $count = 0;

        DataSubjectRequest::query()
            ->where('type', DataSubjectRequestType::Deletion)
            ->where('state', DataSubjectRequestState::Fulfilled)
            ->where('closed_at', '>=', $from)
            ->orderBy('closed_at')
            ->orderBy('id')
            ->each(function (DataSubjectRequest $request) use ($registry, $dryRun, &$failures, &$count): void {
                $count++;
                $subject = $request->subject();
                $mode = $request->mode ?? DeletionMode::Anonymize;
                $label = "{$request->getKey()} (closed {$request->closed_at?->toDateString()}, {$mode->value})";

                if ($dryRun) {
                    $this->line("  would re-run {$label}");

                    return;
                }

                $failed = [];

                foreach ($registry->all() as $module => $handler) {
                    try {
                        $handler->delete($subject, $mode);
                    } catch (Throwable $exception) {
                        $failed[] = $module;
                        $this->error("  {$label}: {$module} failed: {$exception->getMessage()}");
                    }
                }

                if ($failed === []) {
                    $this->line("  re-ran {$label}");
                } else {
                    $failures++;
                }
            });

        $this->info(sprintf(
            '%s %d fulfilled deletion request(s) since %s%s.',
            $dryRun ? 'Would re-run' : 'Re-ran',
            $count,
            $from->toDateString(),
            $failures > 0 ? "; {$failures} had a failing module (see above, run it again)" : '',
        ));

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
