# ADR-0092: Tickets of a closed event are locked for self-service

**Status:** accepted (2026-10-23, operator; decision log Round 13, D-ADM-10,
D-RES-15; GitLab #621 for Admission and the seats slice for Resources). Amends
ADR-0085: this lock is computed from the event's lifecycle, not stored as a row
on the ticket. Builds on ADR-0004, ADR-0015, ADR-0060 and ADR-0090.

## Context

On 2026-10-23 the operator found that a buyer could still take back, hand out
or invite a ticket, and re-seat it, on an event that was long over: "tickets of
past and imported events should be locked". On staging all six events are
Eventula imports. SX26 to SX30 are `concluded`; SX31 is imported and still
upcoming (`published`, 23 imported tickets, none with a holder). On the dev
instance some past events (sx310, SXTest) are still `published`.

Nothing in the code asked an event's end or state. `AssignHolder`,
`UnassignHolder`, `IssueAdmissionClaimLink` and `ClaimAdmission` ask only the
ADR-0085 ticket locks; Resources' seat Actions ask only that a claim is
reachable, and one of them (`SetRowGroupName`) already closed at the event's
start. Neither module may read Event's tables (ADR-0004), and ADR-0085's lock is
a row written by *another module's request* for a record of its own (a
competition entry, a pickup order) — not a fact about the event.

The operator answered the three questions the report raised: the lock follows
the event's **lifecycle** ("a way to lock the tickets would be enough, or to
conclude the past events"), with no clock rule and no import rule; it covers
**holders and seats**; and **organisers may still correct**.

## Decision

1. **A closed event is a concluded, archived or cancelled one.** The event's
   lifecycle state is the only trigger. Not the end date: an event that has
   run past its end and is still `published` is open until someone concludes
   it, and an import of an upcoming event (SX31) must stay open. Not the import
   marker either: an imported past event arrives `concluded` (the import
   creates it straight into its final state and announces it), so it is locked
   by what it is, not by how it came. An event never reopens, so any one of the
   three states is enough, and each module keeps the first it hears.

2. **Each module learns it in its own read model (ADR-0004).**
   - Admission: `admission_event_summaries.closed_at`, a nullable instant.
     `Listeners\ProjectEventSummary::handleConcluded()`, `handleArchived()` and
     `handleCancelled()` stamp it with the closing event's own instant. The
     update is conditional on `closed_at IS NULL`, so the first stamp stays; a
     later archive, a repeat or a replay move nothing. The row is created when
     the event was never heard (an import, a brand that predates the
     projection). `Support\EventClosing` reads it.
   - Resources: `resource_event_windows.concluded_at` beside the `archived_at`
     and `cancelled_at` the window already holds; `ResourceEventWindow::isClosed()`
     is concluded or archived or cancelled.

   Both listeners are synchronous: the first holder or seat change after the
   conclusion's commit is already refused.

3. **The lock is computed, not stored (amends ADR-0085).** ADR-0085 writes one
   `admission_locks` row per ticket and per origin reference, because the
   record that rests on the ticket belongs to another module and ends on its
   own schedule. A closed event is different: it is one fact about one event,
   it never ends, and nobody has to release it. Writing a lock row per ticket
   when an event concludes would be a sweep over thousands of rows that can
   drift from the event it mirrors, and it would need the same "who releases it"
   answer ADR-0085 point 10 spends a repair command on. So the guard reads the
   event's own flag: one indexed query inside the Action's transaction. The
   ticket-lock table, `AdmissionLockedException`, `TicketHolding`'s lock
   preference and the ticket manager's *Locked* badge are unchanged; the two
   guards sit side by side and a ticket can be refused by either or both.

4. **Self-service is refused; the organiser corrects.**
   - Admission refuses, with `Exceptions\EventClosedException` ("This event is
     over, so its tickets can no longer change hands."), the buyer's
     `AssignHolder` (to themselves or to someone else) and `UnassignHolder`
     (`ACTOR_MANAGER`), `IssueAdmissionClaimLink` (the invitation) and
     `ClaimAdmission` (the claimant). The guard runs inside the same
     transaction and right after the same `FOR UPDATE` on the admission row as
     ADR-0085's, and before it. The desk (`ACTOR_OPERATOR` holding
     `admission.assign-holder` / `admission.reassign-holder`) still changes
     holders, and nothing that ends or moves a ticket on its own goes through
     the guard: cancellation, refund, quantity reduction, crew release and
     account merge are not holder changes by a person. `IssueAdmissionClaimLink`
     and `ClaimAdmission` carry no operator path, so they ask unconditionally.
     Withdrawing a standing invitation (`RevokeClaimLink`) stays allowed: it is
     harmless, and the buyer may tidy up.
   - Resources refuses a buyer or holder to pick or change a seat, pick or
     unbind a seat in a row, switch rows or name the group; the organiser's
     seat tools (reserve, place, release, move a row, swap, transfer) and the
     system paths (the release on a cancellation, a refund or a revoked ticket,
     expiring holds) pass, and a test keeps them passing on a closed event.

5. **What the person sees.** The ticket manager's controllers turn the
   exception into the same form error as a locked ticket (`holder`, `email`);
   a claim link opened after the event closed is the 410 of an expired one
   (the landing page and the redemption), which tells the bearer of a forwarded
   link nothing about the booking. `TicketManagerData.eventClosed` makes each
   row drop *This one is mine*, *Invite*, *Take back* and the link to copy,
   and show an *Event is over* badge with the sentence; the seat stays shown.
   The seat picker and the row seat page render the plan read-only under the
   same note, with no way to save ("This event is over, so its seats can no
   longer change."). The public seat plan is unchanged.

6. **Rollout: `event:replay-details --with-state`, once.** Rows that predate the
   columns have no stamp, so events that were already over would stay open.
   The replay fires the *current* lifecycle event of each event and only that
   one (`EventStateAnnouncer::lifecycleEventFor()`), which is why a handler is
   written for each of the three and why `EventArchived` alone must close: an
   archived event is never re-announced as concluded. Both handlers are
   idempotent and keep the first stamp, which is what `--with-state` requires
   of a listener on a lifecycle event. Until the replay has run, an old event is
   open; no guard fails closed on a missing row. A past event that is only
   `published` is not closed by the replay: the organiser concludes it in the
   console (*Start event*, then *Conclude event*, since `ConcludeEvent` is legal
   from `running` only).

7. **A missing projection is open, not closed.** An event with no summary row
   (Admission) or no window (Resources) is treated as open. The refusal is a
   convenience for organisers, not a security boundary; wrongly refusing a
   buyer is the worse failure, and a row exists for every event that was
   created or announced since the projections.

## Alternatives considered

**A clock rule** (refuse once `ends_at` has passed). Rejected by the operator
and by the data: an event runs past its planned end, `ends_at` is editable
after the fact, and an imported event's dates are whatever the source held. A
clock would also lock SX31 the moment its import was wrong about the date.

**An import marker** ("imported tickets are locked"). Rejected: SX31 is
imported and upcoming and must stay open; the import is how a ticket arrives,
not what the event is.

**Writing ADR-0085 locks on conclude.** Rejected for the reasons in point 3,
and because an origin of `admission_locks` is a module with a record to release.

**A Platform contract answering "is this event closed?"**, asked per request.
Rejected: it puts Event on the hot path of every holder and seat change, and
ADR-0004's answer to foreign display data is already a read model fed by the
owner's events — the shape `closed_at` and `concluded_at` take.

**Refusing the organisers too.** Rejected by the operator: a wrong holder or a
mis-seated guest on a past event is corrected at the desk afterwards.

## Consequences

- Any new self-service path that changes who holds a ticket or which seat it
  has must ask the guard of its module (`Support\EventClosing` in Admission,
  `Support\ClosedEventSeats` in Resources), inside its transaction. The rule is
  recorded in `.ai/rules/app-modules-src.md`.
- A listener registered on `EventConcluded`, `EventArchived` or
  `EventCancelled` is run again by `event:replay-details --with-state`; the new
  handlers are idempotent, and anyone adding one owes the same check.
- No counter was added: a refusal is a form error or a 410, like ADR-0085's,
  and there is no process behind it to alert on. A wrongly concluded event
  shows up as the buyer's report, and the organiser's tools still correct it.
- The stamp is the event's own closing instant (`concludedAt`, `archivedAt`,
  `cancelledAt`), so it can be read as "closed since" if a surface ever wants
  to say so.
- Nothing is lost by the lock: the PDF, the calendar file, the door and the
  refund path are untouched, and a ticket can still be downloaded by its
  holder.
