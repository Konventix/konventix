<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Illuminate\Console\Command;
use Konventix\Competition\Actions\LockEntrantTickets;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;

/**
 * Locks the tickets of every live entry that predates the ticket lock
 * (D-CMP-39, ADR-0085, docs/operations.md). Entries made since 0.34.0 lock
 * their players' tickets as they are made; an entry from before has no lock,
 * so its players could still hand their ticket on, and a refund would not
 * take them out. Run once after the deploy, and again after switching the
 * module on for a brand. Safe to re-run: a lock that exists is asked for
 * again, which only refreshes its label.
 *
 * Every competition that is not finished or cancelled, of every brand that
 * runs `competition`; a member without a valid ticket is counted, never
 * removed (`LockEntrantTickets`).
 */
final class LockEntryTicketsCommand extends Command
{
    protected $signature = 'competition:lock-entry-tickets';

    protected $description = 'Lock the tickets of the players of every live tournament entry made before the ticket lock';

    public function handle(ActionDispatcher $dispatcher, ModuleGate $gate): int
    {
        $totals = ['locked' => 0, 'withoutTicket' => 0, 'elsewhere' => 0];

        Competition::withoutBrandScope()
            ->whereNotIn('status', [CompetitionStatus::Finished->value, CompetitionStatus::Cancelled->value])
            ->lazyById()
            ->each(function (Competition $competition) use ($dispatcher, $gate, &$totals): void {
                if (! $gate->isActiveForBrand('competition', $competition->brand_id)) {
                    return;
                }

                $counts = ['locked' => 0, 'withoutTicket' => 0, 'elsewhere' => 0];

                Entrant::withoutBrandScope()
                    ->where('brand_id', $competition->brand_id)
                    ->where('competition_id', $competition->getKey())
                    ->whereIn('state', Entrant::slotHoldingStates())
                    ->lazyById()
                    ->each(function (Entrant $entrant) use ($dispatcher, &$counts): void {
                        /** @var array{locked: int, withoutTicket: int, elsewhere: int} $result */
                        $result = $dispatcher->as(Actor::system('competition:lock-entry-tickets'))->dispatch(LockEntrantTickets::class, $entrant);

                        foreach ($result as $key => $count) {
                            $counts[$key] += $count;
                        }
                    });

                if ($counts['withoutTicket'] > 0 || $counts['elsewhere'] > 0) {
                    $this->components->warn(sprintf(
                        '%s: %d player(s) without a valid ticket, %d on two entries.',
                        $competition->name,
                        $counts['withoutTicket'],
                        $counts['elsewhere'],
                    ));
                }

                foreach ($counts as $key => $count) {
                    $totals[$key] += $count;
                }
            });

        $this->components->info(sprintf(
            'Locked %d ticket(s); %d player(s) without a valid ticket, %d on two entries of one competition.',
            $totals['locked'],
            $totals['withoutTicket'],
            $totals['elsewhere'],
        ));

        return self::SUCCESS;
    }
}
