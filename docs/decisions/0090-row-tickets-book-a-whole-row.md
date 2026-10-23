# ADR-0090: Row tickets book a whole row

**Status:** accepted (2026-10-22, operator discussion; decision log Round 12,
D-REG-27 … D-RES-14; design at
docs/superpowers/specs/2026-10-22-row-tickets-design.md). Amends ADR-0060
§5, §6 and §8 (D-EVT-06). Narrows ADR-0089 §2 for a row ticket's places.
Revised the same day with the operator's answers to four of the design's
interpretations (bank transfer, group name, attendee count, no word filter).
Relies on ADR-0020 (the
exclusion constraint), ADR-0034 (unit mode), ADR-0004 (contracts across
modules) and the per-ticket seat of the 2026-09-18 design (#292).

## Context

The operator wants a ticket type a clan or team buys once: it admits a fixed
number of people (six, say) and books **one whole row** of the hall plan, which
may have more seats than people (ten) — the whole row is blocked for the
group. Rows and single tickets sell from the same plan, the same seats and the
same quota, and the quota counts seats: the row ticket above consumes ten
units though it admits six.

ADR-0060 shaped seating around single places picked after confirmation:

- §5: "A registrant picks after confirmation, never in the registration form
  … There is no hold at submit and no coupling to the cart clock; a seat is
  never parked for an unpaid registration."
- §6: a seat booking is held and confirmed in one transaction; only clocked
  direct holds (booths, devices, the desk) have a deadline the sweep sees.
- §8 (D-EVT-06): a claim carries a `quantity`, "the maximum number of
  places", and the 2026-09-18 design (§12.3) called a quantity above the
  number of admissions "unusable by participants".

A row ticket collides with all three. Whether a completely empty row that fits
the group still exists is a fact of the moment of sale: picked after payment, a
row ticket can be paid for and find a single ticket in every row. The row has
more places than its admissions on purpose. And the existing re-pick
(`AssignPlacesToRegistration`) releases every booking of a claim before it
books the new set — for a row that would unseat every holder who already
picked.

## Decision

1. **A row is a plan entity of its own.** The organiser forms it by hand in
   the editor from any selected places ("Form row"), gives it a label
   ("Reihe 3") and may mark it "groups only". It is independent of the
   layout `group`: a place may be in a group and in a row, and in at most
   one row. The document carries it (`seatRows`, a place's `seatRowId`) and
   `SavePlan` projects it into `resource_seat_rows` and `resources.seat_row_id`
   / `seat_row_position`, like every other projection — booking logic reads
   only the projection.

2. **A row claim books every place of its row, one booking per place, under
   the existing exclusion constraint.** A row ticket's seating grant carries a
   size range (`rowSeatsMin` … `rowSeatsMax`); its claim holds the row it was
   given, and **for a row claim the cap is the row's seat count**, not the
   grant's quantity: `resource_claims.quantity` is set to the row's size when
   the row is booked and on every move. **A claim may therefore cover more
   places than its registration has admissions** (D-EVT-06 amended): the
   places beyond the admissions are deliberately held unbound and never
   offered to anybody else. One place per admission stays the schema's rule
   (`resource_bookings_one_place_per_admission`).

3. **Only a completely empty row can take a row ticket.** A place booked by
   any other claim or reservation, or a blocked place, rules the row out.
   Every place of the row must be live, in one of the grant's categories and
   on a published plan of the event.

4. **The checkout holds the row; this is the one place where a seat is held
   before confirmation, and it is narrow.** Precisely:
   - §5's first rule **stands**: nobody *picks* before confirmation. At
     submission no person chooses anything — Resources takes the first
     fitting empty row itself (first fit, smallest fitting row first), through
     a Platform contract Registration calls inside the submission
     transaction (`Platform\Seating\RowSeating`). The buyer's own choice of
     another row and every holder's choice of a seat happen after
     confirmation, as §5 says.
   - §5's second rule ("no hold at submit, no coupling to the cart clock, a
     seat is never parked for an unpaid registration") **does not hold for a
     row claim**: its row is parked for the unpaid or unapproved registration
     for the life of the checkout, of a pending application or of a deferred
     payment. This is the exception, and it is the only one: single
     tickets keep picking after confirmation with no hold at submit.
     (ADR-0071 point 4's deferred settlement is a different exception — it
     moves the *pick* before confirmation for a deferred payer — and is
     unchanged.)
   - §6 gains a case: on a type without approval a row hold is a **clocked
     hold of N places** (`hold_minutes` 30 by default,
     `resources.row_hold_minutes`), visible to the `resources:expire-holds`
     sweep. The cart's own end releases it
     earlier through the cancellation the cart already causes
     (`CartLineExpired` → `RegistrationCancelled` → the ungated release
     listener). Payment confirms the held bookings; a hold that ran out
     before the payment arrived is taken again (the same row if it is still
     empty, else the first fitting one).
   - **A deferred settlement keeps the row** (operator, 2026-10-22). When
     the payer chooses bank transfer or payment at the entrance (the
     existing ADR-0071 providers: `OrderSettlementDeferred` with `provider`
     `bank_transfer` or `on_site`, `BookPayment` when the money comes),
     `RegistrationAwaitingDeferredSettlement` confirms the held places as
     payment would (ADR-0071 point 4 already treats a deferral as a
     confirmation in Resources): the row is kept from placement with no
     clock, and the quota counts from placement. **Nothing new releases
     it**: an unpaid deferral is cancelled **always by hand from the existing
     lists** — `CancelOverdueBankTransferOrders` for an overdue transfer
     (ADR-0071 point 7), `CancelUncollectedOnSiteOrders` after the event for
     the door — reason `cancelled_unpaid`; Registration cancels the
     unconfirmed registration, the ungated release listener frees every
     place, Registration releases the quota units. A ticket's due day is not
     capped at the event (D-COM-35's cap is for goods), so the organiser's
     list of pending row tickets shows these rows and links to both lists.
   - **Approval is allowed** (operator, 2026-10-22; still a switch of the
     seating grant on an ordinary type): on a type with `approval:
     required` the submission takes the row **without a clock**, counted in
     the quota. Approval keeps it; rejection, the registrant's withdrawal
     and the cart-line expiry of an approval type that settles at submission
     end the registration and release every place and the quota units
     through the same release paths. Pending applications appear in the
     same organiser list.
   - **Invoice is allowed** (operator, 2026-10-22): an `invoice` type, or
     an invoice chosen at checkout (ADR-0091), keeps the row from placement
     without a clock like a deferred settlement; only a person releases it
     — the organiser cancelling the registration, or the unpaid order of a
     registration not yet confirmed. Only `external` settlement stays out.
   - No fitting empty row at submission means **the row ticket is sold out**:
     the submission is refused with nothing written. The quota is then
     consumed with **that row's exact seat count**, last in the transaction
     as every quota consumption is (#454).

5. **All-or-nothing, decided by the database.** The row is locked
   `FOR UPDATE SKIP LOCKED` (two checkouts never wait for each other's row),
   re-checked under the lock, and its places are held in ascending id order
   inside a savepoint. A single ticket that takes one of them in the same
   instant makes one insert fail with `23P01`; the savepoint rolls the
   partial row back and the next candidate is tried. A deadlock (`40P01`) or
   serialisation failure (`40001`) aborts the attempt: Laravel rethrows it
   through every nested level without returning to the savepoint, so the
   outermost caller turns it into "try again" (submission) or retries the
   whole transaction (a move). `resources:probe-seat-race` gains a row race
   that proves it with real processes.

6. **Moving a row maps the picks instead of releasing every seat.** The
   buyer may switch to another completely empty fitting row after
   confirmation; an organiser may move the whole row. `MoveRowClaim` books
   the target row all-or-nothing, re-binds each holder to the place at the
   same position (position = natural order of the places' refs in the row),
   leaves a holder without a counterpart unpicked and tells them, releases
   the old row (`row_moved`) and corrects the quota by the difference in
   seats through `Platform\Seating\SeatUnitLedger`, which Registration binds
   and which refuses a growth the quota cannot take — refusing the whole
   move. `AssignPlacesToRegistration`'s release-everything re-pick refuses a
   row claim. Inside the row, a holder's move or a given-up seat re-holds the
   vacated place unbound in the same transaction, so the row never has a
   free place.

### Alternatives considered

**An own row-seat category or pool** (row seats as a category of their own
with a quota of their own). It needs no new entity and no new hold. Rejected:
the operator decided that rows and singles share seats, plan and quota
(D-REG-28). A pool fixes in advance which seats are row seats and strands
whatever the demand does not match — ten empty row seats while singles are
sold out, or the reverse. Where the organiser does want seats kept for
groups, the per-row "groups only" switch (D-RES-11) says it on exactly those
rows, without a second ledger.

**Pick after purchase, without a hold** — the ADR-0060 shape, the buyer
choosing a row once paid. Rejected: whether a fitting empty row exists is
only true at one instant. Between payment and pick, singles who pick after
their own confirmation may land one seat in every row, and the paid row
ticket has nothing left to book: a refund case created by the system itself.
"Sold out" must be true at the moment of sale, so the row has to be taken
then; a hold that lives only as long as the checkout is the smallest thing
that makes it true.

**Book the row as a single resource** (one `resources` row per seat row, one
booking for the whole row — in unit mode, or in quantity mode with the row's
size as capacity). One insert instead of ten, no partial rows to roll back.
Rejected: a single ticket books a *place*, a different `resource_id`, so the
exclusion constraint would never see a row booking and a single booking on
the same seat collide. "The row is completely empty" would become an
application check across two resources — exactly the class ADR-0020 rejected
("a raw insert, a data fix or a second write path breaks it silently") and
ADR-0034 accepts only for booth space. Everything that reads a seat — the
picker's availability, the console occupancy, the public plan, the check-in
seat locator, Admission's `admission_seats`, the per-ticket binding with its
one-place-per-admission index — reads per-place bookings; a row booking would
need a second reading in each. Per-place bookings keep the collision a
database fact at the cost of N inserts and a retry loop, which §5 bounds.

**Reuse the layout `group` as the row.** Rejected by the operator (D-RES-09):
a group is geometry and generation (a linear or grid layout with a label
schema); a row is a booking unit, formed from any places, and a grid group
holds many rows.

## Consequences

- ADR-0060 §5 and §6 are amended as point 4 says; §8's claim quantity is
  amended as point 2 says. ADR-0060's status line names this ADR.
- The `resources:expire-holds` sweep now expires seat bookings: a row
  claim's held places, all of one claim in one transaction.
- ADR-0089 §2's "else the registrant of the claim" does not apply to a row
  claim's unbound places: an unpicked seat of a row names nobody, on the
  public plan and in the console. The group name the buyer sets is shown
  instead (D-RES-14).
- ADR-0064 is unchanged: the public attendee count still counts
  registrants, so a row ticket's buyer counts once like any group purchase.
  Only a row ticket's own figures differ — capacity in its row's seats,
  people in its admissions ("1 row · 6 people · 10 seats", D-REG-28).
- A pending transfer, door payment or application blocks a whole row with no
  clock — a transfer for its payment window (7 days by default, up to 60) and
  beyond — until an operator cancels it by hand from the existing lists, to
  which the organiser's pending list links; the row then returns to sale at
  once.
- Two Platform contracts (`RowSeating` bound by Resources, `SeatUnitLedger`
  bound by Registration), both called inside the caller's transaction, both
  failing closed when unbound. A seat row is only ever locked without waiting
  (`SKIP LOCKED` at checkout and confirmation, `NOWAIT` on a move), and quotas
  are always locked last, so the two contracts add no wait cycle.
- Registration stores the quota units a registration holds
  (`registrations.quota_units`, null meaning `quantity`); every release path
  releases that number, and the ticket-stats figures count it.
- A row ticket's registration has quantity one and no waitlist; it cannot be
  reduced (D-REG-30). Its grant is frozen once the type has sold, like every
  grant.
- Plan saves refuse a change to a booked row's membership, and a delete,
  block or recategorisation of a booked row's place, without offering the
  `release` resolution: a row ticket is moved, never thinned.
- The public occupancy carries which places a row ticket blocks, in the same
  cached entry and under the same TTL as the names of ADR-0089; the group name
  rides along only while the event's public seat-names switch is on. The
  group name has a length limit and organiser moderation, no word filter.
