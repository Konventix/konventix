<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Carbon\CarbonImmutable;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Events\AdmissionCheckInCancelled;
use Konventix\Admission\Events\AdmissionHolderAssigned;
use Konventix\Admission\Events\AdmissionHolderUnassigned;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Events\AdmissionOwnershipAnnounced;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Competition\Models\AdmissionPresence;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Platform\Modules\ModuleGate;

/**
 * Keeps `competition_admission_presence` current (design §6): which person
 * holds which admission, and whether the door has seen it.
 *
 * A competition with `requires_event_check_in` may only check a team in once
 * every roster member has been scanned at the event entrance. Admission owns
 * that fact and this module may not read its tables (ADR-0004), so the fact
 * arrives the only sanctioned way — on Admission's public events. The
 * `Konventix\Admission\Events\` imports here are that sanctioned exception.
 *
 * **This is not a second copy of Admission's own presence table.** Admission
 * built one for the live hub, answering "who is inside right now?"; this one
 * answers "has the door ever seen this person at this event?" and is fed from
 * the same public events rather than by reaching across the boundary.
 *
 * Every handler is an upsert on the admission's own ULID, so creation, holder
 * changes and a scan converge on one row in any arrival order — a scan heard
 * before the issue (a replay out of sequence) creates the row with what it
 * knows and the holder fills in later. That is what makes the projection
 * idempotent and replayable (ADR-0004).
 *
 * **Gated on the *event's* brand** (ADR-0003), not the request's: a scan at
 * the door runs on the entrance host, a revocation on a webhook, and neither
 * carries Competition's brand in context. A brand that does not run
 * tournaments stores none of this, and #298's second acceptance criterion
 * asks for the short circuit by name.
 *
 * **What the gate costs, and how it is repaired (#718).** The eligibility and
 * name projections are deliberately ungated so a brand that switches
 * Competition on mid-event finds them already filled. This one cannot be:
 * a scan heard while the module was off is never stored. The backfill event
 * `AdmissionOwnershipAnnounced` now carries the admission's earliest standing
 * `in` scan (`firstCheckedInAt`, #720), so `admission:announce-ownership`
 * restores `checked_in_at` — after the module is switched on, and after a
 * queued scan stamp was lost. It follows a live scan: gated on the event's
 * brand, only `in` scans (the command sends accepted, uncancelled ones),
 * and it only adds a stamp or moves it earlier, never later and never null,
 * so a re-run converges and a cancelled check-in stays the cancel handler's.
 *
 * From #330 until ADR-0085 the §5.1 signup gate read this table too; since
 * 0.34.0 it asks Platform's `TicketHolding`. The holder still serves the
 * console's person search and the demand export, and the buyer (D-CMP-49)
 * tells the signup page that somebody bought a ticket nobody is named on yet.
 *
 * Registered explicitly in `CompetitionServiceProvider::registerListeners()`;
 * modular's event discovery is off and must stay off (.ai/rules/listeners.md).
 * `ModuleGate` is resolved inside the handler, never constructor-injected —
 * a listener built by the boot-time dispatcher would otherwise hold the
 * worker's container under Octane (.ai/rules/listeners.md).
 */
final class ProjectAdmissionPresence
{
    /**
     * **`AdmissionIssued` is an addition to §6's list, not a replacement for
     * it.** `AdmissionHolderAssigned` stays the main path for an ordinary
     * attendee and §6 is right about that: `IssueAdmissionsForRegistration`
     * writes `holder_user_id` **null** on every registration-derived
     * admission and emits `AdmissionIssued(holderUserId: null)`; the holder
     * is named later, by `ClaimAdmission` or `AssignHolder`, which is what
     * emits `AdmissionHolderAssigned` (ADR-0032).
     *
     * `AdmissionIssued` earns its place for the one case that never emits a
     * second event: **a crew badge**. `IssueCrewAdmission` creates the
     * admission already `Assigned` — a badge belongs to a named person from
     * the moment it exists — and names the holder on `AdmissionIssued` alone.
     * Without this handler no crew member would ever be at the door as far as
     * this read model is concerned.
     *
     * The other addition, `AdmissionOwnershipAnnounced`, is the only way an
     * admission that predates this read model enters it at all (see
     * `handleOwnershipAnnounced()`). Resources' `ProjectAdmission` consumes
     * the identical five events for the identical two reasons. Recorded in
     * the design's §14.
     */
    public function handleIssued(AdmissionIssued $event): void
    {
        $this->upsert($event->admissionId, $event->brandId, [
            'event_id' => $event->eventId,
            'holder_user_id' => $event->holderUserId,
            'buyer_user_id' => $event->buyerUserId,
            ...$this->referenceOf($event->ticketReference),
        ]);
    }

    /**
     * **The main path, and the one §6 names.** An ordinary attendee's
     * admission is issued with no holder and gets one here, when the ticket
     * is claimed or an organizer assigns a name to it. Nearly every row in
     * this table learns its `holder_user_id` from this handler; the other two
     * cover a crew badge and the backfill.
     */
    public function handleHolderAssigned(AdmissionHolderAssigned $event): void
    {
        $this->upsert($event->admissionId, $event->brandId, [
            'event_id' => $event->eventId,
            'holder_user_id' => $event->holderUserId,
        ]);
    }

    /**
     * The admission lost its holder. The row stays and so does the scan: the
     * *admission* was at the door, and the next person named on it inherits
     * nothing about themselves — `holder_user_id` is what the roster check
     * matches on, so clearing it is enough to stop counting the old holder.
     *
     * Admission refuses this after a check-in, so in practice a scanned
     * admission never reaches here at all.
     */
    public function handleHolderUnassigned(AdmissionHolderUnassigned $event): void
    {
        $this->upsert($event->admissionId, $event->brandId, [
            'event_id' => $event->eventId,
            'holder_user_id' => null,
        ]);
    }

    /**
     * The door accepted the admission. Only direction `in` counts: an `out`
     * scan is somebody stepping outside for a cigarette, and the question
     * this table answers is "has the door seen them", not "are they inside
     * right now" — that one is Admission's own presence table, for the hub.
     *
     * The timestamp is the *first* `in` scan and is never moved by a later
     * one: a re-entry does not make somebody more present, and keeping the
     * first makes a replay converge on the same row whatever order it takes.
     */
    public function handleCheckedIn(AdmissionCheckedIn $event): void
    {
        if ($event->direction !== 'in') {
            return;
        }

        $row = $this->find($event->admissionId, $event->brandId);

        if ($row === null) {
            return;
        }

        $row->forceFill([
            'brand_id' => $event->brandId,
            'event_id' => $event->eventId,
            // Anchored to UTC before the datetime cast formats it: the cast
            // writes the digits in whatever zone the instant carries.
            'checked_in_at' => $row->checked_in_at ?? CarbonImmutable::parse($event->scannedAt)->utc(),
        ])->save();
    }

    /**
     * A door check-in was undone (D-ENT-06). When the admission has no other
     * standing `in` row (`remainsCheckedIn` false) the door has not seen it
     * after all, so the timestamp goes back to null. The row stays and no row
     * is created: a cancel for an admission never projected is a no-op.
     */
    public function handleCheckInCancelled(AdmissionCheckInCancelled $event): void
    {
        if ($event->remainsCheckedIn || ! $this->gateIsOpen($event->brandId)) {
            return;
        }

        AdmissionPresence::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->whereKey($event->admissionId)
            ->update(['checked_in_at' => null]);
    }

    /**
     * A revoked admission admits nobody, so the row goes (design §6:
     * "cleared by `AdmissionRevoked`"). Deleting rather than nulling the
     * timestamp: the holder's other admissions, if any, still stand on their
     * own rows, and a row that says "scanned, but void" is a trap for the
     * next reader.
     */
    public function handleRevoked(AdmissionRevoked $event): void
    {
        if (! $this->gateIsOpen($event->brandId)) {
            return;
        }

        AdmissionPresence::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->whereKey($event->admissionId)
            ->delete();
    }

    /**
     * The backfill (#292's `admission:announce-ownership`): every admission
     * that existed before this read model did needs one announcement to
     * appear in it, and this is the **only** way such a row ever gets here —
     * the issue and the claim happened before anything was listening. A
     * revoked one is removed rather than stored.
     *
     * It restates who holds an admission and whether it stands. It does
     * **not** carry a scan timestamp, which is why the class docblock says
     * what a missed projection costs.
     */
    public function handleOwnershipAnnounced(AdmissionOwnershipAnnounced $event): void
    {
        if (! $this->gateIsOpen($event->brandId)) {
            return;
        }

        if ($event->state === 'revoked') {
            AdmissionPresence::withoutBrandScope()
                ->where('brand_id', $event->brandId)
                ->whereKey($event->admissionId)
                ->delete();

            return;
        }

        $this->upsert($event->admissionId, $event->brandId, [
            'event_id' => $event->eventId,
            'holder_user_id' => $event->holderUserId,
            'buyer_user_id' => $event->buyerUserId,
            ...$this->referenceOf($event->ticketReference),
        ]);

        $this->restoreCheckedInAt($event);
    }

    /**
     * The repair for a lost scan stamp (#718): the earliest standing `in` scan
     * the announcement carries, written the way a live scan writes it but
     * also moved earlier when the stored one is later (a late offline scan
     * heard first). Never later, never cleared.
     */
    private function restoreCheckedInAt(AdmissionOwnershipAnnounced $event): void
    {
        if ($event->firstCheckedInAt === null) {
            return;
        }

        $first = CarbonImmutable::parse($event->firstCheckedInAt)->utc();

        $row = AdmissionPresence::withoutBrandScope()->whereKey($event->admissionId)->first();

        if ($row === null || ($row->checked_in_at !== null && ! $first->lessThan($row->checked_in_at))) {
            return;
        }

        $row->forceFill(['checked_in_at' => $first])->save();
    }

    /**
     * The ticket reference to write, or nothing: an event without one (an
     * admission older than #360) must not blank a reference an earlier event
     * already stored, so the column is only part of the write when there is
     * a value. The demand export (D-CMP-45) is the only reader.
     *
     * @return array<string, string>
     */
    private function referenceOf(?string $ticketReference): array
    {
        return $ticketReference === null || $ticketReference === '' ? [] : ['ticket_reference' => $ticketReference];
    }

    /**
     * `brand_id` is stated from the payload through `forceFill()`, never mass
     * assigned and never taken from ambient context: this runs off any host,
     * usually with no brand resolved at all (.ai/rules/models.md, ADR-0010).
     *
     * **A tombstoned holder is written as null** (#336): `handleIssued()`,
     * `handleHolderAssigned()` and `handleOwnershipAnnounced()` are the three
     * writers of `holder_user_id` and all three route through here, so the
     * guard lives once, in the one place, rather than three times at the
     * call sites. The buyer (D-CMP-49, written by the first and the last of
     * them) gets the same guard.
     *
     * @param  array<string, string|null>  $values
     */
    private function upsert(string $admissionId, string $brandId, array $values): void
    {
        $row = $this->find($admissionId, $brandId);

        if ($row === null) {
            return;
        }

        foreach (['holder_user_id', 'buyer_user_id'] as $column) {
            $userId = $values[$column] ?? null;

            if ($userId !== null && ParticipantProfile::isErased($userId)) {
                $values[$column] = null;
            }
        }

        $row->forceFill(['brand_id' => $brandId, ...$values])->save();
    }

    /**
     * The existing row, or a new unsaved one — or null when the module is off
     * for this brand, which is every handler's short circuit (#298).
     */
    private function find(string $admissionId, string $brandId): ?AdmissionPresence
    {
        if (! $this->gateIsOpen($brandId)) {
            return null;
        }

        /** @var AdmissionPresence|null $row */
        $row = AdmissionPresence::withoutBrandScope()->whereKey($admissionId)->first();

        return $row ?? new AdmissionPresence(['admission_id' => $admissionId]);
    }

    private function gateIsOpen(string $brandId): bool
    {
        return app(ModuleGate::class)->isActiveForBrand('competition', $brandId);
    }
}
