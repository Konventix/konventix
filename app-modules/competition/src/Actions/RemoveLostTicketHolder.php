<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Competition\Actions\Concerns\ForfeitsOpenMatches;
use Konventix\Competition\Actions\Concerns\MaintainsTeamRoster;
use Konventix\Competition\Actions\Concerns\NotifiesRosterMembers;
use Konventix\Competition\Actions\Concerns\RetiresAnEntrant;
use Konventix\Competition\Data\EntrantNoticeData;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\WithdrawalReason;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EntryTicket;
use Konventix\Platform\Audience\TicketHolding;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * A player's locked ticket stopped holding (D-CMP-39, amending D-CMP-05;
 * ADR-0085): Admission revoked it — a cancellation, a refund, a quantity
 * reduction, a crew release — or refused to lock it because it was no
 * longer the person's valid ticket. Reached from
 * `Listeners\RemoveLostTicketHolders` on `AdmissionUnlocked`.
 *
 * In this order:
 *
 * 1. **Nothing to do** when `competition_entry_tickets` has no row for this
 *    entrant and admission (`EntryTicket`): the member already left, the
 *    entry already ended, or this is a redelivery of an unlock that was
 *    handled. That row is the idempotency key, and it is taken under a row
 *    lock after the team's (two unlocks of one revocation, one per entry of
 *    the team, may run side by side) and the competition's and the
 *    entrant's (`lockCompetitionOf()`, the order every retiring writer
 *    uses).
 * 2. **Another valid ticket** (`TicketHolding::admissionIdFor()` asked
 *    again): the person still holds one for the event — a second ticket, a
 *    crew badge — so that one is locked under the same entry and nobody
 *    leaves. An answer naming the very admission that just stopped holding
 *    is not asked about again (it can only mean a brand mismatch, and a new
 *    request would loop): it is logged and left.
 * 3. **No ticket left — the member leaves.**
 *    - **The only player** (a solo entry, or the last member of a team) —
 *      the entry is withdrawn with `WithdrawalReason::TicketLost`, its open
 *      matches forfeited once a result stands, like every withdrawal
 *      (`RetiresAnEntrant`, `ForfeitRetiredEntrants`).
 *    - **In a team** only the member is taken off the roster
 *      (`MaintainsTeamRoster::removeRosterMember()`): captaincy rotates, the
 *      entry becomes `incomplete` and keeps its slot, and the organizer's
 *      fill-up or decline at signup close applies (D-CMP-17). The person
 *      leaves the team, so every entry of that team at the event loses them;
 *      a ticket counts for the whole event.
 *
 *    `competition.entry-withdrawn-by-system` (transactional, `urgent`,
 *    D-CMP-43) goes to the person and, in a team, to its captain, once per
 *    entry they left, after the commit.
 *
 * An inner Action: only the system dispatches it (`SystemOnly`), as
 * `competition:ticket-lost`.
 */
final class RemoveLostTicketHolder implements AuthorizesRows, AuthorizingAction
{
    use ForfeitsOpenMatches;
    use MaintainsTeamRoster;
    use NotifiesRosterMembers;
    use RetiresAnEntrant;
    use SystemOnly;

    public const string RELOCKED = 'relocked';

    public const string MEMBER_REMOVED = 'member_removed';

    public const string ENTRY_WITHDRAWN = 'entry_withdrawn';

    /** The sentence the person who left reads, translated in their own locale. */
    public const string LEFT_DETAIL = 'Your ticket for the event is no longer valid, so you are no longer in this tournament.';

    /** The sentence the captain of a team that lost a member reads. */
    public const string CAPTAIN_DETAIL = 'A member of your team no longer holds a valid ticket for the event and was taken off the roster. The team keeps its place and counts as incomplete until the roster is full again.';

    /**
     * @return string|null what happened (`RELOCKED`, `MEMBER_REMOVED`, `ENTRY_WITHDRAWN`), null for nothing
     */
    public function handle(string $brandId, string $entrantId, string $admissionId): ?string
    {
        return DB::transaction(function () use ($brandId, $entrantId, $admissionId): ?string {
            /** @var Entrant|null $entrant */
            $entrant = Entrant::withoutBrandScope()->where('brand_id', $brandId)->whereKey($entrantId)->first();

            if ($entrant === null || $this->ticketOf($brandId, $entrantId, $admissionId) === null) {
                return null;
            }

            // The team first: one revocation unlocks the person's ticket for
            // every entry of the team at once, and those unlocks may be
            // handled side by side. Serialised on the team, the second finds
            // the first's work done instead of deadlocking on its rows.
            CompetitionTeam::withoutBrandScope()->whereKey($entrant->competition_team_id)->lockForUpdate()->first();
            $this->lockCompetitionOf($entrant);

            /** @var Competition $competition */
            $competition = Competition::withoutBrandScope()->whereKey($entrant->competition_id)->firstOrFail();
            $ticket = $this->ticketOf($brandId, $entrantId, $admissionId, forUpdate: true);

            if ($ticket === null) {
                return null;
            }

            if (! in_array($entrant->state->value, Entrant::slotHoldingStates(), true) || ! $this->entryTicketsHoldIn($competition)) {
                $ticket->delete();

                return null;
            }

            $next = app(TicketHolding::class)->admissionIdFor($ticket->user_id, $competition->event_id);

            if ($next === $admissionId) {
                Log::warning('A lost ticket is still the person\'s valid ticket; the lock is not asked for again.', [
                    'brand_id' => $brandId,
                    'entrant_id' => $entrantId,
                    'admission_id' => $admissionId,
                ]);

                return null;
            }

            if ($next !== null) {
                $ticket->forceFill(['admission_id' => $next])->save();
                $this->requestEntryTicketLock($competition, $entrantId, $ticket->user_id, $next);

                return self::RELOCKED;
            }

            /** @var CompetitionTeam $team */
            $team = CompetitionTeam::withoutBrandScope()->whereKey($entrant->competition_team_id)->firstOrFail();
            $roster = $team->memberUserIds();

            if (! in_array($ticket->user_id, $roster, true)) {
                $ticket->delete();

                return null;
            }

            return count($roster) === 1
                ? $this->withdrawTheEntry($competition, $entrant, $team, $ticket->user_id)
                : $this->takeTheMemberOff($team, $ticket->user_id);
        });
    }

    /**
     * Nobody is left to play: the entry goes, with the system's reason.
     */
    private function withdrawTheEntry(Competition $competition, Entrant $entrant, CompetitionTeam $team, string $userId): string
    {
        $this->retireEntrant($entrant, EntrantState::Withdrawn, WithdrawalReason::TicketLost);

        app(ForfeitRetiredEntrants::class)->handle($entrant->competition_id, $entrant->brand_id);

        $this->tellThemAfterCommit($competition, $team, $userId, null);

        return self::ENTRY_WITHDRAWN;
    }

    /**
     * Only the member leaves; the team keeps its slot, now short. Every
     * entry of the team that locked their ticket is told, each once.
     */
    private function takeTheMemberOff(CompetitionTeam $team, string $userId): string
    {
        $entries = $this->liveEntrantsOf($team);

        $this->removeRosterMember($team, $userId);

        $captainId = $team->captain()?->user_id;

        foreach ($entries as $entry) {
            /** @var Competition $competition */
            $competition = $entry->getRelation('competition');

            $this->tellThemAfterCommit($competition, $team, $userId, $captainId === $userId ? null : $captainId);
        }

        return self::MEMBER_REMOVED;
    }

    private function tellThemAfterCommit(Competition $competition, CompetitionTeam $team, string $userId, ?string $captainId): void
    {
        $url = $this->competitionUrl($competition->brand_id, $competition);

        $this->notifyRosterAfterCommit(
            [$userId],
            $competition->brand_id,
            'competition.entry-withdrawn-by-system',
            new EntrantNoticeData(
                competitionName: $competition->name,
                teamName: $team->name,
                detail: self::LEFT_DETAIL,
                url: $url,
            ),
        );

        if ($captainId === null) {
            return;
        }

        $this->notifyRosterAfterCommit(
            [$captainId],
            $competition->brand_id,
            'competition.entry-withdrawn-by-system',
            new EntrantNoticeData(
                competitionName: $competition->name,
                teamName: $team->name,
                detail: self::CAPTAIN_DETAIL,
                url: $url,
            ),
        );
    }

    private function ticketOf(string $brandId, string $entrantId, string $admissionId, bool $forUpdate = false): ?EntryTicket
    {
        $query = EntryTicket::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('entrant_id', $entrantId)
            ->where('admission_id', $admissionId);

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        /** @var EntryTicket|null $ticket */
        $ticket = $query->first();

        return $ticket;
    }
}
