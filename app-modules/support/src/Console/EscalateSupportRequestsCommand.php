<?php

declare(strict_types=1);

namespace Konventix\Support\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Support\Actions\EscalateSupportRequest;
use Konventix\Support\Models\SupportRequest;
use Throwable;

/**
 * The every-minute tick of the escalation (design 2026-10-15 §5.3):
 * requests whose next stage is due get that stage. The Action re-reads each
 * request under its row lock and decides again - this command only selects
 * and iterates, so a request that gained a reaction since it was selected
 * is skipped and its clock cleared there.
 *
 * A delayed stage 1, and a stage 1 whose listener failed, come from here too.
 * One request failing never stops the others. A failure before the stage
 * is committed (including building the notice) rolls it back and the next
 * minute retries it (for stage 1 the opening listener arms the clock); a
 * failure after the commit (audit event, one send) is logged by the Action
 * and not retried.
 * Registered in `SupportServiceProvider::registerSchedule()`.
 */
final class EscalateSupportRequestsCommand extends Command
{
    public const int CHUNK = 200;

    protected $signature = 'support:escalate';

    protected $description = 'Notify the next escalation stage of support requests nobody has reacted to (Support).';

    public function handle(ActionDispatcher $dispatcher): int
    {
        $escalated = 0;
        $system = $dispatcher->as(Actor::system('support:escalate'));

        $due = SupportRequest::query()
            ->escalationDue(now())
            ->orderBy('next_escalation_at')
            ->limit(self::CHUNK)
            ->get();

        foreach ($due as $request) {
            try {
                if ($system->dispatch(EscalateSupportRequest::class, $request, $request->escalation_stage + 1) !== null) {
                    $escalated++;
                }
            } catch (Throwable $exception) {
                Log::error('Escalating a support request failed before its stage was committed; the tick retries it next minute.', [
                    'request_id' => $request->getKey(),
                    'reason' => $exception->getMessage(),
                ]);
            }
        }

        $this->info(sprintf('Support escalation tick complete: %d request(s) escalated.', $escalated));

        return self::SUCCESS;
    }
}
