<?php

declare(strict_types=1);

namespace Konventix\Identity\Console;

use Illuminate\Console\Command;
use Konventix\Identity\BotGuard\TorExitList;

/**
 * Hourly: fetch the Tor Project's bulk exit list into the cache (#768,
 * D-BOT-01). A failed fetch keeps the last list and still exits cleanly: the
 * fault shows in `identity_tor_exit_list_age_seconds`, not as a failed
 * scheduler task, and registration never depends on it.
 */
final class RefreshTorExitListCommand extends Command
{
    protected $signature = 'identity:refresh-tor-exit-list';

    protected $description = 'Fetch the Tor exit node list that registration is checked against.';

    public function handle(TorExitList $list): int
    {
        if (! config('identity.bot_guard.tor.block')) {
            $this->components->info('Tor blocking is off, nothing to fetch.');

            return self::SUCCESS;
        }

        $list->refresh()
            ? $this->components->info('The Tor exit list was refreshed.')
            : $this->components->warn('The Tor exit list could not be refreshed; the last list stays in use.');

        return self::SUCCESS;
    }
}
