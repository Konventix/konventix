<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EntryTicket;
use Konventix\Platform\Audience\TicketHolding;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Events\AdmissionLockReleased;
use Konventix\Platform\Events\AdmissionLockRequested;
use Konventix\Platform\Locales\LocaleResolver;
use Konventix\Platform\Locales\Locales;
use Konventix\Platform\Models\Brand;

/**
 * A live entry locks every player's ticket (D-CMP-37, D-CMP-39, ADR-0085's
 * integration contract). Every roster Action comes through here, so no path
 * onto or off an entry can forget its lock — the roster changes emit no
 * contract event of their own, and they need none for this:
 *
 * - **Lock** (`lockEntryTickets()`) when a person comes onto a live entry:
 *   the entry itself (`EnterCompetition`, the whole roster), and a join of a
 *   team that already holds slots (`MaintainsTeamRoster::addRosterMember()`:
 *   the code, the desk's add, a move, the fill-up). The admission is what
 *   `TicketHolding::admissionIdFor()` names — asked at call time, never
 *   memoised, and the same rule that decides the gate — and the request is
 *   `AdmissionLockRequested` after the commit, under the entrant's ULID.
 * - **Release** when the entry no longer rests on the ticket: the entrant
 *   leaves the field (`RetiresAnEntrant`: withdrawn, declined, disqualified,
 *   a lost ticket) — every lock of the entrant at once; a member leaves the
 *   team (`removeRosterMember()`: leave, removal, a move, a lost ticket) —
 *   that member's lock on each entry of the team; the competition finishes
 *   or is cancelled — every lock of its entrants. **Locks end at the latest
 *   with the competition**: a finished or cancelled competition locks
 *   nothing and writes no row.
 *
 * What was locked is kept in `competition_entry_tickets` (`EntryTicket`),
 * whose unique index is D-CMP-48's database guarantee: a second live entry
 * of the same person in one competition cannot commit, whatever the read
 * before it saw.
 *
 * The label is what the ticket's buyer, its holder and the console read
 * after "Locked by" / "Gesperrt durch" (ADR-0085 point 7), in the brand's
 * language: "die Anmeldung zu „CS2 5on5“". A rename refreshes it
 * (`refreshEntryTicketLabels()`).
 *
 * Every query escapes `BrandScope` with an explicit brand: these run on the
 * brand host, the operator console and from queue workers (ADR-0029).
 */
trait LocksEntryTickets
{
    /**
     * Puts each person's ticket under this entrant's lock. Refuses a person
     * who holds no valid ticket for the event (the gate, D-CMP-40) and one
     * who already stands on another live entry of the competition (D-CMP-48);
     * either refusal rolls the caller's transaction back.
     *
     * @param  list<string>  $userIds
     */
    protected function lockEntryTickets(Competition $competition, Entrant $entrant, array $userIds): void
    {
        if (! $this->entryTicketsHoldIn($competition)) {
            return;
        }

        $label = self::entryTicketLabel($competition);

        foreach (array_values(array_unique($userIds)) as $userId) {
            // ADR-0085: resolved at call time — a revocation heard in this
            // same request must already be gone from the answer.
            $admissionId = app(TicketHolding::class)->admissionIdFor($userId, $competition->event_id);

            if ($admissionId === null) {
                throw CompetitionEntryException::noTicketInOwnName($userId, $competition->event_id);
            }

            $this->recordEntryTicket($competition, $entrant, $userId, $admissionId);
            $this->requestEntryTicketLock($competition, (string) $entrant->getKey(), $userId, $admissionId, $label);
        }
    }

    /**
     * The entrant left the field: every lock it holds goes, one release for
     * the whole roster (ADR-0085: `admissionId` null).
     */
    protected function releaseEntryTickets(Entrant $entrant): void
    {
        EntryTicket::withoutBrandScope()
            ->where('brand_id', $entrant->brand_id)
            ->where('entrant_id', $entrant->getKey())
            ->delete();

        AfterCommit::dispatch(new AdmissionLockReleased(
            brandId: $entrant->brand_id,
            originModule: self::entryTicketOrigin(),
            referenceId: (string) $entrant->getKey(),
        ));
    }

    /**
     * A person left a team: their lock on each of the team's entries goes,
     * the other members' stay.
     */
    protected function releaseMemberEntryTickets(CompetitionTeam $team, string $userId): void
    {
        $tickets = EntryTicket::withoutBrandScope()
            ->where('brand_id', $team->brand_id)
            ->where('user_id', $userId)
            ->whereIn('entrant_id', Entrant::withoutBrandScope()
                ->where('brand_id', $team->brand_id)
                ->where('competition_team_id', $team->getKey())
                ->select('id'))
            ->get();

        foreach ($tickets as $ticket) {
            $ticket->delete();

            if ($ticket->admission_id !== null) {
                AfterCommit::dispatch(new AdmissionLockReleased(
                    brandId: $ticket->brand_id,
                    originModule: self::entryTicketOrigin(),
                    referenceId: $ticket->entrant_id,
                    admissionId: $ticket->admission_id,
                ));
            }
        }
    }

    /**
     * The competition is over (finished or cancelled): nothing rests on a
     * ticket any more, so every entrant's locks go.
     */
    protected function releaseCompetitionEntryTickets(Competition $competition): void
    {
        $entrantIds = EntryTicket::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->distinct()
            ->orderBy('entrant_id')
            ->pluck('entrant_id')
            ->map(strval(...))
            ->all();

        EntryTicket::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->delete();

        foreach ($entrantIds as $entrantId) {
            AfterCommit::dispatch(new AdmissionLockReleased(
                brandId: $competition->brand_id,
                originModule: self::entryTicketOrigin(),
                referenceId: $entrantId,
            ));
        }
    }

    /**
     * The label is stored on Admission's row (ADR-0085 point 7), so a rename
     * asks for each lock again: the repeat is idempotent and refreshes the
     * wording.
     */
    protected function refreshEntryTicketLabels(Competition $competition): void
    {
        if (! $this->entryTicketsHoldIn($competition)) {
            return;
        }

        $tickets = EntryTicket::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->whereNotNull('admission_id')
            ->orderBy('id')
            ->get();

        $label = self::entryTicketLabel($competition);

        foreach ($tickets as $ticket) {
            $this->requestEntryTicketLock($competition, $ticket->entrant_id, $ticket->user_id, (string) $ticket->admission_id, $label);
        }
    }

    /**
     * ADR-0085's request, after the commit; Admission's listener is
     * synchronous and answers a ticket that is not (or no longer) the
     * person's valid one with `AdmissionUnlocked` `refused`, which
     * `Listeners\RemoveLostTicketHolders` takes up.
     */
    protected function requestEntryTicketLock(Competition $competition, string $entrantId, string $userId, string $admissionId, ?string $label = null): void
    {
        AfterCommit::dispatch(new AdmissionLockRequested(
            admissionId: $admissionId,
            brandId: $competition->brand_id,
            eventId: $competition->event_id,
            holderUserId: $userId,
            originModule: self::entryTicketOrigin(),
            reason: self::entryTicketReason(),
            referenceId: $entrantId,
            label: $label ?? self::entryTicketLabel($competition),
        ));
    }

    /**
     * Locks hold until the competition is over (D-CMP-39): a finished or
     * cancelled competition rests on no ticket.
     */
    protected function entryTicketsHoldIn(Competition $competition): bool
    {
        return ! in_array($competition->status, [CompetitionStatus::Finished, CompetitionStatus::Cancelled], true);
    }

    /** ADR-0085: the origin module's name, which `AdmissionUnlocked` is filtered on. */
    protected static function entryTicketOrigin(): string
    {
        return 'competition';
    }

    /** ADR-0085: this module's machine key for the lock. */
    protected static function entryTicketReason(): string
    {
        return 'competition_entry';
    }

    /**
     * A neutral noun phrase (ADR-0085): it is shown to the buyer, the holder
     * and the console, so never "your entry". Worded in the **brand's**
     * language (`LocaleResolver::forBrand()`) rather than whichever request
     * happens to ask: a lock is requested by a captain's browser, the desk,
     * a queue worker or the backfill, and the stored phrase (point 7) should
     * not depend on which of them it was.
     */
    protected static function entryTicketLabel(Competition $competition): string
    {
        $brand = Brand::query()->withoutGlobalScopes()->find($competition->brand_id);

        return app(Locales::class)->within(
            app(LocaleResolver::class)->forBrand($brand),
            static fn (): string => __('the entry to “:name”', ['name' => $competition->name]),
        );
    }

    /**
     * One row per person and competition. A row of the same entrant is
     * brought up to date; one of another live entrant is D-CMP-48's refusal;
     * one left behind by an entrant that no longer holds a slot is stale and
     * goes. The insert runs in a savepoint, so the unique index's answer to
     * a concurrent join becomes the same refusal and the caller's
     * transaction stays usable until it rolls back.
     */
    private function recordEntryTicket(Competition $competition, Entrant $entrant, string $userId, string $admissionId): void
    {
        /** @var EntryTicket|null $existing */
        $existing = EntryTicket::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->where('user_id', $userId)
            ->first();

        if ($existing !== null && $existing->entrant_id === (string) $entrant->getKey()) {
            if ($existing->admission_id !== $admissionId) {
                $existing->forceFill(['admission_id' => $admissionId])->save();
            }

            return;
        }

        if ($existing !== null) {
            if ($this->entrantStillHoldsASlot($existing->entrant_id, $competition->brand_id)) {
                throw $this->playingElsewhere($competition, $existing, $userId);
            }

            $existing->delete();
        }

        try {
            DB::transaction(function () use ($competition, $entrant, $userId, $admissionId): void {
                $ticket = new EntryTicket([
                    'competition_id' => (string) $competition->getKey(),
                    'entrant_id' => (string) $entrant->getKey(),
                    'user_id' => $userId,
                    'admission_id' => $admissionId,
                ]);
                // brand_id from the competition, never ambient context (ADR-0010).
                $ticket->forceFill(['brand_id' => $competition->brand_id])->save();
            });
        } catch (UniqueConstraintViolationException) {
            /** @var EntryTicket|null $winner */
            $winner = EntryTicket::withoutBrandScope()
                ->where('brand_id', $competition->brand_id)
                ->where('competition_id', $competition->getKey())
                ->where('user_id', $userId)
                ->first();

            throw $this->playingElsewhere($competition, $winner, $userId);
        }
    }

    private function entrantStillHoldsASlot(string $entrantId, string $brandId): bool
    {
        return Entrant::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereKey($entrantId)
            ->whereIn('state', Entrant::slotHoldingStates())
            ->exists();
    }

    private function playingElsewhere(Competition $competition, ?EntryTicket $other, string $userId): CompetitionEntryException
    {
        $teamId = $other === null ? null : Entrant::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereKey($other->entrant_id)
            ->value('competition_team_id');

        return CompetitionEntryException::alreadyPlayingElsewhere(
            $userId,
            (string) $competition->getKey(),
            is_string($teamId) ? $teamId : '',
        );
    }
}
