# ADR-0085: A ticket lock lives in Admission, and "holds a valid ticket" is a Platform contract

**Status:** accepted (2026-10-21; decision log Round 11, D-ADM-08, D-PLT-23,
D-CMP-40, D-COM-21; GitLab #572). Builds on ADR-0004, ADR-0005, ADR-0037.
Hardened the same day after review (#596): points 8 to 10 — the lock order,
the key check and the repair command.

## Context

Two features of release 0.34.0 rest on the same fact. Competition's
pre-signup (F1, D-CMP-37) makes an entry binding only for a person who
holds a valid ticket for the event, and that ticket must not change hands
while the entry stands — otherwise one ticket signs up a whole team in
turn. The shop's pickup at the event (F5, D-COM-21) sells `pickup_at_event`
only to a buyer who already holds a ticket. Neither module may read
`admissions` (ADR-0004), and nothing in the code could answer either
question:

- `Platform\Audience\EventAudience` is too broad — a confirmed registration
  or an accepted shift counts there, a ticket is only one of three ways in.
- Nothing stopped a holder change. `UnassignHolder` refused only after
  check-in; a claim link or "take back" moved a ticket out from under any
  record another module had built on it.

ADR-0037 is the precedent for a cross-module block: Commerce refuses a
refund while an admission is checked in, answered from Commerce's own read
model of Admission's check-in events. That works when the *blocking* module
owns the rule. Here the rule is the other way round: Admission must refuse
its own holder changes because of records it cannot see.

## Decision

1. **"Holds a valid ticket" is `Platform\Audience\TicketHolding`**, in
   `EventAudience`'s shape: a final class Platform binds `scoped()`, asking
   every contributor tagged `TicketHolding::TAG`
   (`Audience\TicketHoldingContributor`). With none tagged it answers
   `false` / `null` — fail closed. Admission tags the one contributor,
   `Audience\AdmissionTicketHolding`, reading its own table. It is not
   memoised: a listener reacting to a revocation in the same request asks
   again and must see the ticket gone.

2. **A valid ticket (D-CMP-40)** is an admission of the event whose
   `holder_user_id` is the person, in state `issued` or `assigned` — crew
   admissions included, revoked and expired not, a ticket the person only
   bought not, check-in irrelevant. When the person holds several,
   `admissionIdFor()` chooses deterministically: **(a)** one already
   locked, so a second entry rests on the same ticket and the others stay
   free to hand on; **(b)** one from a registration before a crew badge,
   because a crew badge ends with its shift assignment and a lock on it
   would release — and the entry with it — whenever a rota is reshuffled;
   **(c)** the oldest (`created_at`, then the ULID).

3. **Admission owns the lock: `admission_locks`** (ULID, `brand_id` copied
   from the admission, `admission_id`, `origin_module`, `reason`,
   `reference_id`, `label`, `created_at`; unique on admission, origin and
   reference). A row is the lock; releasing deletes it. Rows are written
   only by Admission's own Actions (`LockAdmission`,
   `ReleaseAdmissionLocks`, `ReleaseLocksOfRevokedAdmission`), reached from
   synchronous listeners.

4. **The origin module asks and gives up through Platform events**,
   `Platform\Events\AdmissionLockRequested` and `AdmissionLockReleased`.
   They are declared in Platform, not in the origin module, so Admission
   listens to one pair of events whoever asks and imports no module that
   asks; the origin imports only Platform. The repo's request-event
   convention (`RegistrationSettlementRequested`) puts the class in the
   asking module, which works for one asker; a lock has several, and
   Admission would otherwise depend on each of them.

5. **A lock refuses every holder change** — `AssignHolder`,
   `UnassignHolder`, `ClaimAdmission`, `IssueAdmissionClaimLink` — with
   `Admission\Exceptions\AdmissionLockedException`, whose message names
   every lock in the origin's own words ("This ticket is locked by die
   Anmeldung zu „CS2 5on5“, so its holder cannot change."). The check runs
   inside the Action's transaction after the admission row is locked
   `FOR UPDATE`; `LockAdmission` takes the same row lock, so a lock and a
   holder change on one ticket serialise. (`IssueAdmissionClaimLink` asks
   without the row lock: it only offers holder-less tickets, and a request
   only ever locks a held one.) The ticket manager and the
   console ticket page show the lock (a *Locked* badge and the label) and
   the manager's holder actions are disabled.

6. **Cancellation, refund and revocation are never refused.** Every path
   that ends a ticket — `RevokeAdmissionsForRegistration` (cancellation,
   refund), `RevokeUnitsForRegistration` (quantity reduction),
   `RevokeCrewAdmission` (shift released) — emits `AdmissionRevoked`;
   Admission's own synchronous listener removes that admission's locks and
   announces each as `AdmissionUnlocked` with reason `revoked`. The origin
   reacts. An admission kept because it was checked in is not revoked, so
   its locks stay.

7. **The label is stored on the row at request time**, not asked of the
   origin at read time. The refusal is raised inside Admission's write
   path, on any host, possibly while the origin module is gated off for the
   brand; a stored phrase needs no call into another module there. The
   price is that the label is frozen in the requester's locale and wording;
   the origin refreshes it by requesting the same lock again.

8. **One lock order on every path** (#596). The first version locked only
   the lock rows on release, and a release running beside an uncommitted
   `LockAdmission` of the same reference found no row (an uncommitted
   insert is invisible and cannot be row-locked), returned, and the lock
   landed a moment later with nobody left to release it. Now:
   **(a)** the reference's transaction-scoped advisory lock
   (`pg_advisory_xact_lock` over brand, origin and reference — the same
   tool `ExternalReferences` uses for a row that does not exist yet), taken
   first by the two paths that address a reference, `LockAdmission` and
   `ReleaseAdmissionLocks`; **(b)** the admission row(s) `FOR UPDATE`, in
   ULID order; **(c)** the lock rows. `ReleaseLocksOfRevokedAdmission` and
   the holder changes start at (b); `RevokeAdmissionsForRegistration` now
   locks its admissions in ULID order too. A path that holds an admission
   row never waits for a reference lock afterwards, so no two paths can wait
   on each other in a cycle. A release that arrives while the lock is in
   flight waits for its commit and then removes it.

9. **Keys are checked at the door, not by the database** (#596). An
   `origin_module` or `reason` that is empty, carries outer whitespace or is
   longer than its 64-character column, or a `reference_id` that is not a
   ULID, is **refused, not truncated**: nothing is written and the origin
   hears `AdmissionUnlocked` (`refused`), as for any ticket that cannot be
   locked — instead of a database exception inside the synchronous
   listener, in the origin's request after its commit. A truncated key would
   never match the release that names it in full, and two long keys could
   collide. A release naming keys no lock can have releases nothing. The
   `label` alone is cut to its 160 characters: it is prose, not a key.

10. **Orphans are repaired by hand, not reaped** (#596). With point 8 a lock
    and its release can no longer cross; a lock can still outlive its record
    if the origin forgets to release it (a bug, a record deleted outside its
    Action). Admission cannot ask whether the origin's record exists
    (ADR-0004), so there is no automatic reaper and no check on read.
    `admission:release-locks {admission} [--origin=] [--reference=]
    [--dry-run]` lists one ticket's locks and releases them through
    `ReleaseAdmissionLocks`, so each origin hears `released` (runbook:
    `docs/operations.md`, "A ticket that stays locked"). A reconciliation
    the origin drives — announcing its live references so Admission drops
    the rest — is the next step if orphans turn out to be more than a
    rarity.

## The integration contract (for Competition, Commerce and any later origin)

Everything an origin module needs; it imports only Platform classes plus
Admission's two `Events\` classes and its `Enums\AdmissionUnlockReason`
values (as strings).

**Ask whether someone holds a ticket.**
`app(Konventix\Platform\Audience\TicketHolding::class)` — resolve it at call
time, never in a constructor (`.ai/rules/listeners.md`).

- `holds(string $userId, string $eventId): bool`
- `admissionIdFor(string $userId, string $eventId): ?string` — the
  admission to lock, chosen by the rule in point 2.

**Lock it.** After your own transaction commits (dispatch with
`Konventix\Platform\Authorization\AfterCommit::dispatch()` from inside it):

```php
AfterCommit::dispatch(new AdmissionLockRequested(
    admissionId: $admissionId,   // what admissionIdFor() answered
    brandId: $brandId,           // the brand of your record
    eventId: $eventId,           // the event you asked admissionIdFor() about
    holderUserId: $userId,       // the person you asked about
    originModule: 'competition', // your module name, 1 to 64 characters
    reason: 'competition_entry', // your machine key, 1 to 64 characters
    referenceId: $entrantId,     // the ULID of your record — nothing else
    label: __('the entry to “:name”', ['name' => $competition->name]),
));
```

- `label` reads after "Locked by" / "Gesperrt durch": a neutral noun
  phrase in the current locale, at most 160 characters (longer is cut, an
  empty one becomes the module name). It is shown to the ticket's buyer, its
  holder and the console, so not "your entry".
- Admission's listener is **synchronous**: when `event()` returns, the lock
  exists, or a refusal has been announced. It never throws for a domain
  reason — keys that do not fit (point 9) are a refusal too.
- A release you send while your own lock request is still committing waits
  for it and then removes it (point 8); you need not order the two.
- Idempotent per (admission, origin, reference): a repeat writes no second
  lock and emits nothing; it refreshes `reason` and `label`.
- One reference may lock several admissions (a team entry locking each
  member's ticket under the entry's ULID), and one admission may carry
  locks of several origins and references.

**Release it** when your record no longer rests on the ticket (entry
withdrawn, member removed, pickup handed over), after your commit:

```php
AfterCommit::dispatch(new AdmissionLockReleased(
    brandId: $brandId,
    originModule: 'competition',
    referenceId: $entrantId,
    admissionId: $memberAdmissionId, // null: every lock of this reference
));
```

Releasing nothing is a no-op. Synchronous like the request.

**React to `Konventix\Admission\Events\AdmissionUnlocked`** — one event per
lock, dispatched after Admission's commit. Filter on your `originModule`
and match on `referenceId` / `admissionId`. Payload: `lockId` (null when
refused), `admissionId`, `eventId`, `brandId`, `holderUserId` (nullable),
`originModule`, `lockReason` (your `reason`), `referenceId`, `reason`,
`revocationReasonCode` (nullable), `unlockedAt`. `reason` is one of:

- `released` — you asked for it. Nothing to do.
- `revoked` — the ticket ended: cancellation or refund
  (`revocationReasonCode` `registration_cancelled`), quantity reduction
  (`registration_quantity_reduced`), crew release (`assignment_released`).
- `refused` — your request named an admission that was not, or no longer,
  the person's valid ticket of that brand and event (handed on, revoked,
  unknown) and no lock was written.

On `revoked` and `refused`, first ask `TicketHolding::admissionIdFor()`
again for the same person and event: they may hold another valid ticket,
which you then lock with a new request. Only when it answers null has your
record lost its ticket — for Competition, D-CMP-39 (the member leaves, a
solo entry is withdrawn with reason `ticket_lost`). Your listener may be
queued; the revoked state is committed when the event arrives.

**Read models.** `Admission\Events\AdmissionLocked` (`lockId`,
`admissionId`, `eventId`, `brandId`, `holderUserId`, `originModule`,
`reason`, `referenceId`, `lockedAt`) is emitted once per new lock, after
commit; with `AdmissionUnlocked` it is enough to mirror "this ticket is
locked" anywhere.

**What a lock does not do.** It does not stop a cancellation, a quantity
reduction, a refund, a crew release, a check-in, a seat change or an account
merge (`AccountsMerged` moves the holder to the surviving account and the
lock stays with the admission). It holds the holder, nothing else.

## Alternatives considered

**Per-module projections.** Competition and Commerce each keep a read
model of who holds which ticket, fed by `AdmissionIssued`,
`AdmissionHolderAssigned`, `AdmissionHolderUnassigned` and
`AdmissionRevoked` — ADR-0037's pattern. It answers "holds a ticket" (with
the projection's lag), but not the lock: Admission would still let the
holder change and the origin could only react afterwards, which is
exactly what F1 must prevent. It would also mean two copies of D-CMP-40's
rule, and every later origin a third. Rejected: the rule and the refusal
both belong where the holder changes.

**The lock in each origin module, Admission asking a registry of
"may this ticket change hands?" contributors.** Admission would call into
Competition and Commerce inside its own write transaction, on any host,
whether or not those modules are active for the brand, and could not show a
lock in the ticket manager without asking every module per row. Rejected
for the stored row.

**Lock labels from a Platform registry the origin contributes to**
(`RoomSubjectRegistry`'s shape, ADR-0078). Live and translated per viewer,
but the refusal and the ticket manager would call into the origin module
per lock, and an origin gated off would leave the lock unnamed. Rejected
for the stored label (point 7); revisit if mixed-language consoles make
the frozen wording a problem.

**Refusing cancellations and refunds of a locked ticket.** Would let a
competition entry hold money hostage. D-ADM-08 settles it: they release.

## Consequences

- Admission gains a write path driven by other modules' events; the
  Actions are `SystemOnly` and dispatched as `admission:lock`,
  `admission:unlock` and `admission:release-locks` (ADR-0015).
- `admission_ticket_locks_total{brand, outcome}` (`locked`, `released`,
  `revoked`, `refused`) is on the sale dashboard's "Holders and invites" row
  (ADR-0059). A run of `refused` is a holder change racing an entry.
- A future producer of `AdmissionState::Expired`, or any other way an
  admission stops being valid, must emit `AdmissionRevoked` (or release the
  locks itself), or the locks outlive the ticket.
- Wave 2 of 0.34.0 integrates Competition (signup lock, D-CMP-39 reaction)
  and Commerce (pickup check, D-COM-21) on this contract alone.
