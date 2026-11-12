<?php

declare(strict_types=1);

namespace Konventix\Identity\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Konventix\Identity\Accounts\UnconfirmedAccounts;
use Konventix\Identity\Actions\PurgeUnconfirmedAccount;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * `identity:purge-unconfirmed-accounts` (#771, D-BOT-05): removes accounts
 * whose address was never confirmed `--days` days after sign-up and that hold
 * nothing, through the normal subject deletion.
 *
 * Off by default. While `identity.unconfirmed_cleanup.enabled`
 * (IDENTITY_UNCONFIRMED_CLEANUP_ENABLED) is off the command is a dry run
 * whatever its options say; switched on, it deletes unless `--dry-run` is
 * given. The output is counts and reason codes only, never a name or an
 * address; `--ids` adds account ids (the operator's handle on one account,
 * not personal data in themselves). One run removes at most `--limit`
 * accounts.
 */
final class PurgeUnconfirmedAccountsCommand extends Command
{
    protected $signature = 'identity:purge-unconfirmed-accounts
        {--dry-run : Only count and explain, delete nothing}
        {--days= : Minimum age in days (default: IDENTITY_UNCONFIRMED_CLEANUP_DAYS, 7)}
        {--limit= : Most accounts to remove in one run (default: IDENTITY_UNCONFIRMED_CLEANUP_MAX_PER_RUN, 200)}
        {--ids : List account ids per outcome}
        {--why : With --ids, the reason codes of every account that stays}';

    protected $description = 'Delete accounts that never confirmed their address and hold nothing (off until switched on; dry run first)';

    public function handle(UnconfirmedAccounts $accounts, ActionDispatcher $dispatcher): int
    {
        $days = $this->option('days') === null ? UnconfirmedAccounts::days() : (int) $this->option('days');
        $limit = $this->option('limit') === null ? UnconfirmedAccounts::maxPerRun() : (int) $this->option('limit');

        if ($days < 1 || $limit < 1) {
            $this->components->error('--days and --limit must be positive numbers.');

            return self::FAILURE;
        }

        $switchedOn = UnconfirmedAccounts::enabled();
        $dryRun = $this->option('dry-run') === true || ! $switchedOn;

        if (! $switchedOn) {
            $this->components->warn('The cleanup is switched off (IDENTITY_UNCONFIRMED_CLEANUP_ENABLED), so this is a dry run: nothing is deleted.');
        }

        $candidates = 0;
        $reasons = [];
        $stays = [];
        $removable = [];
        $removed = [];
        $skipped = 0;
        /** @var array<string, list<string>> $whyStays */
        $whyStays = [];

        $accounts->candidates($days)->orderBy('id')->chunkById(200, function ($users) use ($accounts, $dispatcher, $days, $limit, $dryRun, &$candidates, &$reasons, &$stays, &$removable, &$removed, &$skipped, &$whyStays): void {
            /** @var User $user */
            foreach ($users as $user) {
                $candidates++;
                $keep = $accounts->keepReasons($user);

                if ($keep !== []) {
                    $stays[] = (string) $user->getKey();
                    $whyStays[(string) $user->getKey()] = $keep;

                    foreach ($keep as $reason) {
                        $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
                    }

                    continue;
                }

                $removable[] = (string) $user->getKey();

                if ($dryRun) {
                    continue;
                }

                if (count($removed) >= $limit) {
                    $skipped++;

                    continue;
                }

                $started = $dispatcher->as(Actor::system(PurgeUnconfirmedAccount::ACTOR))
                    ->dispatch(PurgeUnconfirmedAccount::class, $user, $days);

                if ($started !== true) {
                    $stays[] = (string) $user->getKey();
                    $reasons['changed-while-running'] = ($reasons['changed-while-running'] ?? 0) + 1;
                    array_pop($removable);

                    continue;
                }

                $removed[] = (string) $user->getKey();
            }
        });

        ksort($reasons);

        $this->line(sprintf('Never confirmed and older than %d days: %d account(s).', $days, $candidates));
        $this->line(sprintf('Hold nothing, %s: %d.', $dryRun ? 'would be deleted' : 'qualify', count($removable)));
        $this->line(sprintf('Stay, with something to keep them: %d.', count($stays)));

        if ($reasons !== []) {
            $this->table(['Why an account stays', 'Accounts'], array_map(
                fn (string $reason, int $count): array => [$reason, (string) $count],
                array_keys($reasons),
                array_values($reasons),
            ));
        }

        if (! $dryRun) {
            $this->line(sprintf('Deleted through the subject deletion: %d.', count($removed)));

            if ($skipped > 0) {
                $this->line(sprintf('Left for the next run (limit %d): %d.', $limit, $skipped));
            }

            Log::info('Unconfirmed account cleanup ran.', ['days' => $days, 'candidates' => $candidates, 'deleted' => count($removed), 'kept' => count($stays)]);
        } else {
            $this->line('Dry run: nothing was changed.');
        }

        if ($this->option('ids') === true) {
            $this->line('Ids '.($dryRun ? 'that would be deleted' : 'deleted').': '.implode(' ', $dryRun ? $removable : $removed));
            $this->line('Ids that stay: '.implode(' ', $stays));

            if ($this->option('why') === true) {
                foreach ($whyStays as $id => $codes) {
                    $this->line($id.': '.implode(', ', $codes));
                }
            }
        }

        return self::SUCCESS;
    }
}
