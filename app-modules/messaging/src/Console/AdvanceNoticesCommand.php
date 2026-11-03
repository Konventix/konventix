<?php

declare(strict_types=1);

namespace Konventix\Messaging\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Actions\AdvanceNotice;
use Konventix\Messaging\Models\Notice;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Throwable;

/**
 * The every-minute tick of the notice chains (#649 AP3; Support's
 * `support:escalate`, generalised): notices whose next stage is due get it.
 * The Action re-reads each notice under its row lock and decides again —
 * this command only selects and iterates, so a notice acknowledged since it
 * was selected is skipped and its clock cleared there.
 *
 * It works through every due notice in batches, not one batch of 200 (#483):
 * a notice that fails is re-armed a minute ahead by the runner, which moves
 * it behind the others, so a notice that keeps failing at the head of the
 * queue cannot starve the rest. A run stops after `MAX_BATCHES` batches; the
 * next minute picks up the remainder. Failures are counted in the output as
 * well as logged. Registered in `MessagingServiceProvider::registerSchedule()`
 * with `withoutOverlapping()`.
 */
final class AdvanceNoticesCommand extends Command
{
    public const int CHUNK = 200;

    public const int MAX_BATCHES = 10;

    protected $signature = 'messaging:advance-notices';

    protected $description = 'Notify the next stage of notices nobody has reacted to (Messaging).';

    public function handle(ActionDispatcher $dispatcher): int
    {
        $advanced = 0;
        $failed = 0;
        $system = $dispatcher->as(Actor::system('messaging:advance-notices'));
        $seen = [];

        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $due = Notice::query()
                ->due(CarbonImmutable::now())
                ->whereKeyNot(array_keys($seen))
                ->orderBy('next_stage_at')
                ->orderBy('id')
                ->limit(self::CHUNK)
                ->get();

            if ($due->isEmpty()) {
                break;
            }

            foreach ($due as $notice) {
                $seen[(string) $notice->getKey()] = true;

                try {
                    if ($system->dispatch(AdvanceNotice::class, $notice) !== null) {
                        $advanced++;
                    }
                } catch (Throwable $exception) {
                    $failed++;
                    Log::error('Advancing a notice failed before its stage was committed; the tick retries it.', [
                        'notice_id' => (string) $notice->getKey(),
                        'reason' => $exception->getMessage(),
                    ]);
                }
            }
        }

        $this->info(sprintf('Notice tick complete: %d notice(s) advanced, %d failed.', $advanced, $failed));

        return self::SUCCESS;
    }
}
