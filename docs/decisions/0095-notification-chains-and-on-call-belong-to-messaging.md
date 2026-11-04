# ADR-0095: Notification chains and on-call belong to Messaging

**Status:** accepted (2026-11-02, operator interview; decision log Round 20,
D-NTF-01 … D-NTF-13; GitLab #649). Amends ADR-0041 (Messaging gains notice
types, chains and an on-call plan beside topics, log, suppression and digests).
Replaces the Support-only model of
`docs/superpowers/specs/2026-10-15-support-escalation-design.md`, whose rules
D-ESC-01 … D-ESC-12 stay valid and move to Messaging. Builds on ADR-0004,
ADR-0015 and ADR-0048 point 3. Its checkout half is ADR-0094.

## Context

Support learned in #464 that telling every role holder at once is the wrong
default: one request produced 68 mails to 17 admins. It built stages, groups, a
clock with night pause and a history, inside Support. Commerce has the same
problem and no such machinery: nine call sites fan ten kinds of notice
(`OperationsNoticeKind`) out to every holder of `commerce.manage-products`. On
one production instance that was 119 urgent mails in three weeks, almost all
for abandoned checkouts (ADR-0094). A second copy of the machinery in Commerce
would repeat the work; Messaging already owns delivery, topics, quiet hours and
the log.

## Decision

1. **Messaging owns notification chains (D-NTF-01).** Stages, groups, targets,
   the clock with night pause, stop on reaction, once per stage, the recipient
   guard, audit and history are generalised from Support's tables
   (`support_escalation_*`) into Messaging's. The Support escalation moves
   there with unchanged behaviour (D-ESC-01 … D-ESC-12).

2. **Modules register notice types (D-NTF-02).** Like topics: key, label,
   topic, template, default chain, default delivery mode, and a contract for
   visibility (who may see the case), reaction and payload. Payload and texts
   stay with the module (ADR-0048 point 3). Messaging reads no foreign tables
   (ADR-0004); it asks the module's contract. A module raises a notice through
   one Action (`RaiseNotice`: type, brand, subject, dedupe key, payload), which
   replaces the loop over role holders.

3. **Chains per operator and notice type (D-NTF-03).** A stage may optionally
   be limited to brands.

4. **Reaction is acknowledging (D-NTF-04).** For a notice without a case of its
   own: a button in the in-app inbox and on the admin page, and a signed link
   in the mail. The first acknowledgement stops further stages and shows to the
   other recipients ("acknowledged by X at HH:MM"). Support keeps its own
   reactions (seen, assigned, reply, state change).

5. **Delivery mode per notice type (D-NTF-05).** `chain`, `daily summary`,
   `in-app only` or `off`. `off` creates nothing; `daily summary` creates the
   case without stages.

6. **Default chain for Commerce notices (D-NTF-06).** Without configuration
   (the same idea as D-ESC-08): stage 1 = `platform.access-admin` holders of the
   operator, at once; stage 2 = `commerce.manage-products` holders of the
   brand, after 240 min, with night pause.

7. **Daily summary (D-NTF-07, D-NTF-08).** At 08:00 in the brand's time zone,
   to the people of stage 1 of that type's chain, skipped when empty. The new
   type `commerce.checkout-abandoned` defaults to it: count, total, buyers with
   repeated abandons and no later purchase (at least 2 abandoned checkouts or 3
   payment attempts) and a link to the filter. No single notice per abandon.

8. **Scope of the switch (D-NTF-09).** Support and all ten Commerce notice
   types: StockExhausted, PaymentFailed, PaymentReconciled, PaymentReversed,
   DisputeOpened, PaymentUnapplied, UnitRefundFailed, SweepCancelledUnsettled,
   LegacyPaymentReversal, DeferredOrderPlaced. Admission
   (`AuthorizesHolderChange`) and `messaging.dunning-notice` follow in an issue
   of their own.

9. **On-call plan (D-NTF-10, D-NTF-11).** One plan per operator, without areas:
   a weekly pattern (weekday, start, end, people; across midnight allowed) plus
   exceptions (swap, holiday, event weekend), in the operator's time zone. A
   stage target "on call" is resolved when the stage fires. If nobody is on
   call the stage counts as reached with nobody notified, the history says so
   and the next stage follows at once. The stage's night pause applies to this
   target too (a switch per stage, like D-ESC-04).

10. **Out of scope: metric alerting (D-NTF-12).** Alerting in
    VictoriaMetrics/vmalert is independent of this decision and gets rules and
    chains of its own. The out-of-band alert of D-SUP-10 stays; it is in
    addition to the notice, never instead of it.

11. **Release (D-NTF-13).** Everything in 0.37.0, no earlier patch. Production
    follows the staging test on the operator's go, also during the SX31 sale.

## Alternatives considered

**A chain engine in Commerce, copied from Support.** Rejected: two clocks, two
guards, two histories, and the next module would copy a third.

**Fix only the abandon notices.** Rejected: nine call sites would still page
every role holder for a payment failure or a dispute.

**Per-area on-call plans, iCal export, SMS or pager targets.** Not now; the
plan has one list per operator and the targets stay in-app and mail.

## Consequences

- A module that wants to tell the orga calls `RaiseNotice` and registers a type;
  a hand-written loop over role holders is a defect.
- Support's old escalation tables stay until 0.39.0 for a rollback; the data
  moves to Messaging's, the history stays visible, and the old admin page
  redirects.
- A misconfigured chain can reach nobody. The chain page warns about it and the
  log says `notice reached nobody`, as Support does today.
- Until an operator sets up chains and the on-call plan, the default chain
  applies; on a small instance a real payment problem first reaches only the
  operator admins, and the second stage follows after 240 minutes.
- Permissions: `messaging.manage-notice-chains` (operator only), granted by
  migration to every role holding `support.manage-escalation`.
