<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\LocksEntryTickets;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Puts the tickets of one live entry under its lock after the fact
 * (D-CMP-39, ADR-0085) — the backfill for entries made before the lock
 * existed, run by `competition:lock-entry-tickets`. Every member is asked on
 * their own, in a savepoint each, so one who cannot be locked leaves the
 * others locked:
 *
 * - **locked** — the member's valid ticket (`TicketHolding`) now rests on
 *   the entry, or already did and its label is refreshed (the request is
 *   idempotent on Admission's side);
 * - **without ticket** — the member holds no valid ticket. Nothing is
 *   removed: the entry was made before a ticket was asked of everyone, and
 *   D-CMP-39 takes out a member who *loses* a ticket. The desk sees them;
 * - **elsewhere** — the member already stands on another live entry of the
 *   competition (two entries kept by an account merge); the first keeps the
 *   lock and the desk decides which one plays.
 *
 * An inner Action: only the system dispatches it (`SystemOnly`).
 */
final class LockEntrantTickets implements AuthorizesRows, AuthorizingAction
{
    use LocksEntryTickets;
    use SystemOnly;

    /**
     * @return array{locked: int, withoutTicket: int, elsewhere: int}
     */
    public function handle(Entrant $entrant): array
    {
        return DB::transaction(function () use ($entrant): array {
            $counts = ['locked' => 0, 'withoutTicket' => 0, 'elsewhere' => 0];

            /** @var Competition|null $competition */
            $competition = Competition::withoutBrandScope()->whereKey($entrant->competition_id)->first();

            if ($competition === null
                || ! $this->entryTicketsHoldIn($competition)
                || ! in_array($entrant->state->value, Entrant::slotHoldingStates(), true)) {
                return $counts;
            }

            foreach ($entrant->memberUserIds() as $userId) {
                try {
                    DB::transaction(fn () => $this->lockEntryTickets($competition, $entrant, [$userId]));
                    $counts['locked']++;
                } catch (CompetitionEntryException $refusal) {
                    $refusal->playerAlreadyPlayingElsewhere() !== null
                        ? $counts['elsewhere']++
                        : $counts['withoutTicket']++;
                }
            }

            return $counts;
        });
    }
}
