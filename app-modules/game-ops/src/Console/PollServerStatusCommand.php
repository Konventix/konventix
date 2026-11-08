<?php

declare(strict_types=1);

namespace Konventix\GameOps\Console;

use Illuminate\Console\Command;
use Konventix\GameOps\Status\ServerStatusPoll;
use Throwable;

/**
 * Probes the game servers worth watching and records what it finds (#760,
 * D-GOP-20, D-GOP-24). Run by the scheduler every `status.poll_seconds`
 * (30 by default). One round is bounded by the probe timeouts
 * (`ProbeRound`), so the command never outlives its slot by much;
 * `withoutOverlapping` guards the rest. A failure is reported, never thrown:
 * the next round starts fresh.
 */
final class PollServerStatusCommand extends Command
{
    protected $signature = 'game-ops:poll-status';

    protected $description = 'Probe the game servers of running events and record their status and history.';

    public function handle(ServerStatusPoll $poll): int
    {
        try {
            $this->info('Probed '.$poll->run().' server(s).');
        } catch (Throwable $exception) {
            report($exception);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
