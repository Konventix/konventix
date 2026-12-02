# Registration — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`.

## Purpose

Registration owns the **commercial and contractual act** of signing up for an
event: a person or an organization agrees to attend, exhibit, speak, or help,
under the terms of a `RegistrationType`. A Registration is a contract with an
invoice recipient and a status — it is not a person's ticket. One Registration
grants **N** access rights and resource claims (ADR-0005): an exhibitor
registration for "Musterfirma GmbH" produces one booth booking, five crew
admissions, ten visitor admissions, and one invoice. Registration decides *who
is entitled to what*; other modules materialize those entitlements.

## Owns

- **`RegistrationType`** — the offer, described by explicit axes instead of
  implicit assumptions (ADR-0005):

  | Axis | Values |
  |---|---|
  | `visibility` | `public` / `link` / `invite_only` |
  | `approval` | `none` / `required` |
  | `settlement` | `free` / `instant` / `invoice` / `external` |
  | `confirmation_gate` | `on_submit` / `on_approval` / `on_payment` |
  | `grants` | admissions, roles, resource claims, seating |

  Four fundamentally different processes run on this one model: visitor ticket
  = `public` / `none` / `instant` / `on_payment`; exhibitor = `public` /
  `required` / `invoice` / `on_approval`; speaker = `invite_only` / `none` /
  `free` / `on_submit`; crew = `invite_only` / `none` / `free` /
  `on_approval`. `sales_start`/`sales_end` are nullable columns on the type.
  The sales window is stored as instants, not ADR-0027 wall-clock times
  (#218). A type may also carry a **door phase** (#823, "Abendkasse", ADR-0017
  amendment): `door_starts_at` (an instant), `door_fee_net` (per unit, net)
  and `door_payment_methods` (empty = the type's own list). From the start,
  `RegistrationType::inDoorPhase()` is true; a *fresh submission* then pays
  base plus fee on its one line, labelled "<name> (incl. <fee> door fee)", and
  sends the door's methods (`paymentMethodsAt()`, `defaultPaymentMethodAt()`;
  `allowedPaymentMethods()` stays the type's own list, which the editor reads).
  A waitlist conversion, an amendment, a confirmation after approval and "Pay
  now" keep their price and the type's normal methods. Not a frozen axis. The
  public offers and the form carry a `DoorPhaseData` block, and the offer caches
  expire on the start. Guarded in `GuardsTypeConfiguration`: a fee needs a priced
  type, door methods are accounts (no invoice, none on an invoice-only type), and
  the start lies before the sales end.
- **`EntryCondition`** and the `registration_type_entry_condition` pivot
  (ADR-0066, D-REG-17/18) — what a reduced fare rests on: the sentence a
  registrant ticks (`assertion_text`, verbatim), the document the door will
  ask for (`document_hint`), and how it is meant to be checked
  (`verification`: `self_declared` / `document_at_door` /
  `operator_checked`). Brand-wide and reusable, with an optional `event_id`
  pinning a one-off condition to one event; the stable `key` is what travels
  to the door and onto the ticket, the ULID is what a Compliance policy
  binding points at. Conditions are **archived, never deleted**, and the set
  on a type stays editable after the type has sold — `entryConditions` is
  deliberately **not** one of `GuardsTypeConfiguration::frozenAxes()`
  (D-REG-19). `operator_checked` is advisory and fills a worklist; a blocking
  check is `approval: required` on the type (D-REG-22).
  `registration_types.alternative_registration_type_id` is nullable and used
  for exactly one thing: the "buy the regular ticket instead" link beside a
  refused submission (D-REG-21).
- **`EntryConditionAssertion`** — the evidence: one row per
  `(registration, condition)` whatever the registration's `quantity`
  (D-REG-20), carrying `assertion_text_snapshot` and `verification_snapshot`
  as they stood when the declaration was made, plus what was later decided
  about it (`asserted` / `verified` / `refused` / `waived`, with a bounded
  `reason_code` and `decided_via: console|door`). The snapshot is why the
  condition may be reworded freely: evidence may not change under the person
  who gave it. A condition added to a live type writes **no** row for the
  registrations that already exist — the console shows *not asserted*
  instead — and removing one from a type leaves the historic rows standing.
  A refusal records a fact: it never revokes an admission and never reaches
  Commerce.
- **`Registration`** — the contractual act itself. Carries the invoice
  recipient (which may be an organization rather than the submitting user), the
  registration status, the answers given on the registration form, and
  `quantity`: how many units of the offer this act buys. Quantity is a
  Registration fact chosen at submission and never edited afterwards —
  not in the cart, not on the order — bounded by the type's
  `max_quantity_per_registration` (nullable, null means one, so a type opts
  in) and by what the type's quotas still have left. It multiplies the quota
  units held, the settlement line's quantity and every grant's own
  multiplicity. It is edited in exactly one direction and by exactly one
  Action: `ReduceRegistrationQuantity` (D-REG-15) takes `1 <= N < quantity`
  units back off a **confirmed** registration, releases that many units to
  every quota the type draws on one at a time (so the waitlist, which stays
  one unit per entry, makes N offers rather than one), writes a
  `RegistrationQuantityReduction` row whose ULID is the idempotency key
  every other module keys on, and emits `RegistrationQuantityReduced`.
  Removing the last unit is refused — that is a cancellation, and
  `CancelRegistration` owns it — and a reduction never touches an
  amendment's own units, so a later cancellation still releases each unit
  exactly once. The capability is `registration.reduce-registration-quantity`,
  deliberately not part of `registration.desk`: the reduction moves money
  through Commerce without the operator ever opening the order. Buyer
  self-service is a later item.
  `registrant_user_id` is required, never nullable: **D-REG-08**
  (`docs/inventory/decision-log.md` Round 5) settled that registrants must
  hold an account in Phase 1 — guest registration (a registrant with no
  Identity account) is deferred, since it needs a non-account subject
  identity from Compliance and its own ADR. The public submission routes
  enforce this with `auth` middleware in front of the Action's own guard.
- **Two independent status fields.** `confirmation_gate` decouples confirmation
  from payment (ADR-0005): registration status and payment status are separate
  fields and neither implies the other. An invoice-settled exhibitor is
  confirmed on approval while its payment is still open and monitored through
  due dates and dunning; a `free` crew registration has no payment story at
  all.
- **`RegistrationAmendment`** — one delta applied to an already-confirmed
  registration (ADR-0036): the grants that were added and, when the addition
  costs money, the lines charged for them. Amendments **add grants only** — a
  type change re-opens settlement, approval and gate at once, so that stays
  cancel-and-recreate. The row's ULID is load-bearing outside this module: it
  is Commerce's order idempotency key and Admission's delta issuance key, which
  is what lets one registration carry N orders without a replay creating an
  N+1st. Money is conditional — added crew badges come with an exhibitor's
  package, so a free amendment materializes admissions without an order, an
  invoice, or any disturbance to the immutable original (ADR-0031).
- **`Quota`** — a standalone entity, not a column on a type. Quotas are
  consumed and released by registrations and may be referenced by more than one
  `RegistrationType`. A submission consumes `registrations.quantity` units
  (one, unless the type opted into a larger
  `max_quantity_per_registration`), an amendment consumes one unit per added
  admission, and cancellation releases the submission's own `quantity`
  *plus* every amended one — consume and release are symmetric or capacity
  leaks. A submission asking for more units than remain is refused as a
  `quantity` form error naming what is left; a submission that finds
  *nothing* left still queues on the waitlist, which keeps its one-unit
  semantics (a promotion holds one unit and a conversion buys one).
  `resource_type_id` (design §12b, #282) is an optional, nullable link to a
  Resources seat category — a plain ULID, no FK (ADR-0014) — set on the quota
  form so one quota can be a category's ceiling: `AdjustQuotaOnPlaceSupplyChanged`
  is the only reader.
  **Every quota lock is taken in `quotas.id` order** (#233), declared once on
  `RegistrationType::quotas()` rather than at each of the six call sites that
  run `->quotas()->lockForUpdate()->get()`. Unordered, the rows came back in
  pivot-scan order, which differs per type: two concurrent submissions on two
  types sharing two quotas locked them in opposite orders and deadlocked.
- **The approval workflow** — submission, review, approval, rejection, and the
  record of who decided what and when.
- **Grant definitions** — how many admissions of which role, which resource
  claims, and which seating (categories, mode, number of places) a confirmed
  registration of a given type is entitled to. The definition lives here; the
  resulting admissions, bookings and seat claims do not. A grant's
  `quantity` is the per-unit multiplicity; the registration's own quantity
  multiplies it **once**, in `ConfirmRegistration`'s `RegistrationConfirmed`
  payload, so Admission, Resources and Community read the final count and
  never learn that a registration has a quantity at all. `grants` is one of the
  axes `GuardsTypeConfiguration` freezes once a type has registrations
  (ADR-0060), so a seating grant is an operational ordering constraint, not
  something added after the fact: it must be on the type before the type sells
  anything, never appended once registrations exist.
- **Invitation tokens** for `invite_only` types and link tokens for `link`
  visibility.
- **Cancellation and withdrawal** of the contractual act.
- The **price and tax-treatment declaration** on the `RegistrationType`,
  including the net-vs-gross display flag, which hangs on the type and not on a
  global setting (ADR-0006). Registration declares it; Commerce applies it.
  Every public surface of this module — the `event.landing` slot, the
  `tickets-for-event` block, the `shop.index` slot and the registration form —
  shows what the offer *costs* beside what it declares (#234, D-COM-20):
  `PublicOffers::endPricesFor()` asks Platform's
  `Pricing\EndPriceCalculator`, which Commerce binds, and nothing here
  imports `Commerce\Tax\*` or learns a tax rate. Where nothing answers, the
  declared net amount is shown with its "excl. VAT" label.
  A **waitlist entry pins the declaration it was created with** (D-0.8.2-2,
  #8) beside the billing party it already snapshotted: a promotion settles
  at the price the registrant saw when they joined the queue, not at what
  the type costs weeks later. The *whole* value object is pinned, tax class
  and display flag included — pinning the amount alone would charge a
  gross-displayed type a gross nobody was shown, and pinning the class
  freezes no tax law, because the rate for a class and the treatment (§19,
  reverse charge) are both resolved in Commerce at settlement time
  (ADR-0017, ADR-0030). A `free` type pins nothing, and an entry with no pin
  — every row queued before the column existed — falls back to the type's
  current declaration.
  The registration page declares the `registration.coupons` slot (#440) —
  other modules' notices before submission, rendered by component name; the
  context is scalars (`brandId`, `eventId`, `registrationTypeId`,
  `settlement`, `userId`, `previewUrl`, `inviteToken`). Commerce fills it with the code field
  for an `invoice` type and with the personal coupons an `instant` registrant
  holds for the event.
- **The `ticket-stats` static-page block** (D-REG-25, D-REG-26, #601) — how
  many tickets of an event are sold, on any composed page, registered through
  `registerBlockTypes()` beside `tickets-for-event` (ADR-0003). Stored
  payload, `Data\TicketStatsBlockData`: `eventId`; `mode` `event` (one
  event-wide sum) or `types` (one row per selected type, at least one);
  `registrationTypeIds` (in `event` mode an optional restriction — none means
  every type of the event); `display` `numbers` (sold, total and a bar — the
  default) or `status` (available / only a few left / sold out);
  `fewLeftThreshold` (remaining places at or below which a row says "only a
  few left"; 0 never does; default 10; counts for no more than half of a
  row's total, so it cannot say so from the first ticket on, #706); an optional `label`. Resolved into
  `Data\TicketStatsResolvedData` (`found`, `heading`, `display`, `rows`), each
  row a `TicketStatsRowData` (`name`, `state`, `salesStart`, `sold`, `total`,
  `available`). The block answers `found: false` for an unknown, cross-brand,
  draft, unlisted or archived event (`EventSummary::scopeListedPublicly()`,
  as `tickets-for-event`) and when its selection resolves to no type (one that
  occupies nothing is none, D-REG-33) — a draft event's sales never reach a
  public page.
  *The figures* are `Stats\PublicTicketStats`' — SQL aggregates, not
  `EventRegistrationStats`, which loads every row into PHP for the console.
  **Sold** is `SUM(quantity)` of the active registrations (`Submitted`,
  `Approved`, `Confirmed` — a cart hold is a `Submitted` registration and
  counts), per type; never `quota.consumed`, which a blocked place, a place
  reserved for the organisation (`AdjustQuotaOnPlaceSupplyChanged`) and an
  open waitlist offer move as a sale does. **Available** is
  `capacity - consumed` of the quota (a blocked place is not available).
  **Total** is the capacity minus the units the quota holds *without* a
  registration behind them — `consumed` minus the active registrations of
  every type that draws on the quota — so sold and available always add up
  to it. A *group* of types (one type, or the event sum) has one ceiling
  (D-REG-26): the distinct quotas of its types, where a quota that covers
  *every* type of the group (the event capacity) replaces the narrower ones —
  several such quotas are conjunctive, the tightest (least available) decides
  — and the totals and availabilities of what remains are added. Sold is the
  group's active registrations, each once. A group with a type on no quota has
  no ceiling: `total` and `available` are null, the row prints "N sold" and no
  bar. **A type that occupies nothing is not in a group at all** (D-REG-33):
  one whose grants hold neither an admission nor a seating grant — none, or
  resource claims only — leaves the snapshot, so it is no row of a `types`
  block, its sold units are in no sum, its sale window does not move a state,
  and its lack of a quota does not take the ceiling away from the rest of the
  event. A type that grants an admission or a seat and draws on no quota still
  gives no ceiling. A selection of only such types is an empty selection: the
  block answers `found: false`. `state` is `before-sale` (no type of the
  group is on sale and a start lies ahead; `salesStart` is the earliest), else
  `in-carts` (a ceiling, nothing available, and the places would come back if
  the open cart holds lapsed — #706; no count of the holds leaves the class) or
  `sold-out` (the same without that — even after the window closed),
  else `after-sale` (no type is on sale), else `few-left`, else `on-sale`. In
  `status` display the rows carry the state and nothing else: `sold`, `total`
  and `available` are null in the props, not merely hidden by the component.
  *Caching*: `ViewerIndependent` (the same for everyone) and `LimitsCacheTtl`
  at the next sale start or end of the selected types, so the composition
  cache and the guest page cache flip "starts on…" to "on sale" on time
  (`PublicOffers::ttlFor`). The aggregates are cached once per event, for all
  blocks and selections, as plain arrays in `BrandCache::rememberIn()` — scope
  `event:{id}`, 30 seconds — and the state is computed from the snapshot's sales
  windows at resolve time, never cached with the numbers. A registration does
  not move the scope: bumping per sale would switch the cache off during the
  rush it exists for, and the composition cache above it would not see the
  bump anyway; the TTLs are the freshness (seconds to a few minutes on a guest
  page, no polling). A write to a type does move the scope
  (`InvalidateShopOffers`); a quota's capacity or link edit waits for the TTL.
  *Editor*: `ProvidesEditorContext` hands the composer
  `Data\TicketStatsEditorOptionsData` — the brand's registration types of
  events that are not archived, with their visibility — typed through
  `BlockEditorProps<Data, Options>`; the editor shows a placeholder with one
  sentence on what the block will show, because no live preview exists, and
  warns that a link- or invitation-only type listed in `types` mode is named
  on the public page. **The picker does not offer a type that occupies
  nothing** (D-REG-34, #626): one whose grants hold neither an admission nor
  a seating grant never shows (D-REG-33), so `editorContext()` filters on
  `RegistrationType::occupiesCapacity()` — the filter `PublicTicketStats`
  applies — and the 2000-type limit counts the offered types. A stored block
  that already selects only such types is not rewritten and keeps rendering
  nothing; the editor ticks nothing for them, its placeholder says the block
  shows nothing (not "one sum over every type"), the next tick drops the
  orphaned ids, and "Clear" stays available while a selection is stored. *Accessibility*: a status region with a labelled
  heading, every figure printed as text beside a decorative bar, colour never
  the only carrier of a state, design tokens only, the sale start through the
  shared date helpers in the reader's zone.
  *The same figures elsewhere* (D-EVT-16, #623): `Stats\RegistrationEventCapacity`
  binds Platform's `Sales\EventCapacity` for the `event-hero` block's capacity
  bar. It is this block's default row — `mode` event, no type filter, exact
  numbers — over the same `PublicTicketStats` snapshot, so the hero's
  percentage (seats sold against the total, rounded down, capped at 100) and
  this block's "sold of total" are one calculation. It owes the same listing
  rule (`EventSummary::scopeListedPublicly()`) and answers null — no bar — for
  an event that is not listed, has no registration types, or has no ceiling (a
  type that grants an admission or a seat and is on no quota, or a total of
  zero). A type that occupies nothing is left out of these figures exactly
  as of the block's (D-REG-33, #625): the bar shows on an event whose only
  quota-less type grants neither.
- **Who is registered for an event, for Messaging** — answers Messaging's
  `Contracts\RegisteredAudience` (`Audience\ConfirmedRegistrantsAudience`,
  #102): every account with a confirmed registration for the event on that
  brand, each once, from this module's own table. Messaging narrows the ids
  to the brand's active members through Identity; no model crosses.

## Does not own

| Nearby concept | Owned by |
|---|---|
| A person's access right, badge, ticket token, check-in | **Admission** — Registration grants admissions; it never issues, validates, or scans them |
| Cart, `Order`, `Invoice`, payment records, dunning, refunds, PSP settlement | **Commerce** — Registration learns payment outcomes from events, never from Commerce models (ADR-0006) |
| Coupons (discount codes) and their redemption | **Commerce** (ADR-0079) — distinct from Registration's invitation tokens, which gate access to an `invite_only` type rather than a price. For `invoice`-settled types the form carries the code field: `SubmitRegistrationData::$couponCodes`, quoted and reserved through Platform's `Pricing\CouponQuote` inside `SubmitRegistration` / `JoinWaitlist`; Registration imports nothing of Commerce (ADR-0004) |
| The booth, seat, room, or device itself, its inventory and its booking record | **Resources** — a registration expresses a *claim*; the booking is created and held there |
| The event, its dates, and its venue | **Event** |
| The user account, profile, and authentication of the registrant | **Identity** — Registration keeps a registrant read model populated from Identity's events (ADR-0004) |
| Platform authorization roles and permission grants | **Platform** plus per-brand role data (ADR-0013). A granted role such as `exhibitor_crew` is an admission label, not a Gate role |
| Confirmation mails, reminders, and any message delivery | **Messaging** |
| Consent records, policy acceptance, GDPR export and deletion orchestration | **Compliance** — Registration contributes its own `src/Gdpr/` exporter |
| Shift planning for crew whose registration was confirmed | **Staffing** |
| Brand resolution, theming, navigation registry, module activation | **Platform** |

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
Payloads carry ULIDs and scalars — never Eloquent models.

| Event | Emitted when | Payload |
|---|---|---|
| `RegistrationSubmitted` | A registration form is accepted and persisted | `registration_id`, `registration_type_id`, `event_id`, `brand_id`, `registrant_user_id`, `settlement`, `confirmation_gate`, `submitted_at` |
| `RegistrationApproved` | A reviewer approves a registration on an `approval: required` type | `registration_id`, `approved_by_user_id`, `approved_at` |
| `RegistrationRejected` | A reviewer rejects it | `registration_id`, `rejected_by_user_id`, `reason_code`, `rejected_at` |
| `RegistrationConfirmed` | The type's `confirmation_gate` has been passed — the one event that materializes entitlements | `registration_id`, `registration_type_id`, `event_id`, `brand_id`, `registrant_user_id`, `confirmed_at`, `grants` (list of `{kind, role, quantity, resource_type_id, resource_type_ids, seating_mode, row_seats_min, row_seats_max}` scalars; `resource_type_ids` and `seating_mode` are set on `kind: seating` only, the trailing `row_seats_min`/`row_seats_max` on a row grant only — null everywhere else, #611; the grant of a crew-seat type, #803, also carries `source: 'crew_seat'`, and no other grant has a `source`). `quantity` is the grant's own multiplicity **times the registration's quantity** — multiplied here and nowhere else. Trailing, optional: `entry_condition_keys` (ADR-0066) and `registration_type_name` (#329, the type's name at confirmation, for Admission's attendee list; null from an emitter that predates it) |
| `RegistrationAwaitingDeferredSettlement` (ADR-0071) | The payer chose to settle later (bank transfer or at the entrance) and approval no longer stands in the way; the registration stays unconfirmed with `payment_status = pending`. Emitted once — on the first deferral, or on approval of a registration already deferred. Resources consumes it like `RegistrationConfirmed`; Admission deliberately does not | `registration_id`, `brand_id`, `event_id`, `registration_type_id`, `registrant_user_id`, `provider`, `grants` (same shape and multiplication as `RegistrationConfirmed`), `awaiting_since`, and the trailing optional `due_on` (the bank transfer's calendar day as Commerce announced it, null at the entrance — row tickets' pending list shows it, #614) |
| `RegistrationSettlementRequested` | A registration on a `settlement` of `instant` or `invoice` needs an order. **Gate-dependent emission:** `on_payment` types emit at submission (paying must precede confirming), all other gates emit at confirmation — the two points partition, no double emission. A priced amendment emits a third time, keyed on itself. `external` never emits: money moves off-platform, and door payment is a Commerce POS concern (ADR-0018) | `registration_id`, `registration_type_id`, `event_id`, `brand_id`, `settlement`, `billing_party` (scalars incl. address, `country_code`, `vat_id`), `lines` (list of `{label, quantity, unit_amount_net, tax_class}` — the declared tax *class*, never a rate: Commerce resolves the rate and treatment, ADR-0017/ADR-0030. The initial request is one line at the registration's own `quantity` and the type's **per-unit** net (a fresh submission in the type's door phase: base plus fee, with the fee named in the label, and the door's methods, #823), so the cart and the order both multiply; an amendment sends the delta's own lines), `price_display` (`net` / `gross`), `terms_days`, `requested_at`, `request_key` (the ULID of whatever requested settlement — the registration for the initial request, the amendment for a delta; Commerce's order idempotency key, ADR-0036), `saleStartsAt`/`saleEndsAt` (nullable ISO-8601 instants. Null means *not window-bound*: the window travels only with a fresh registration, never with a waitlist conversion, a post-approval confirmation or a priced amendment, #218), `paymentMethods`/`defaultPaymentMethod` (the type's payment methods and pre-selected one, taken off the type at every request — the door phase's for a fresh submission in it; null list = *no narrowing*, which an empty list always travels as — ADR-0091, #616) |
| `RegistrationAmended` | Grants are added to an already-confirmed registration (ADR-0036). Always emitted; the money side is separate and conditional, so a free amendment — crew that comes with an exhibitor's package — emits only this | `registration_id`, `amendment_id`, `registration_type_id`, `event_id`, `brand_id`, `registrant_user_id`, `grants` (**only the added** grants, same scalar shape as `RegistrationConfirmed`), `amended_at` |
| `RegistrationCancelled` | The contractual act is cancelled by organizer or registrant | `registration_id`, `cancelled_by_user_id`, `reason_code`, `cancelled_at` |
| `RegistrationPurged` | `registration:purge-abandoned` deletes a registration whose checkout was abandoned (cart hold ended it, never paid/confirmed/invoiced) 30 days after `cancelled_at` (D-CHK-06). Consumers drop their rows keyed on `registration_id`; it is not a business fact about a person | `registration_id`, `brand_id`, `event_id`, `purged_at` |
| `RegistrationQuantityReduced` | An operator took units off a **confirmed** registration (D-REG-15) — the subtractive counterpart of `RegistrationAmended`, and the only partial cancellation there is | `registration_id`, `reduction_id` (the idempotency key downstream modules key on), `registration_type_id`, `event_id`, `brand_id`, `registrant_user_id`, `removed_units`, `previous_quantity`, `new_quantity`, `removed_grants` (**only what is taken away**, same scalar shape as `RegistrationConfirmed.grants` and already multiplied by `removed_units`), `reason_code`, `reduced_by_user_id`, `reduced_at`. **Consumer ordering is part of the contract:** Admission's listener is synchronous and throws when fewer than `removed_units` admissions are free, Commerce's is queued `afterCommit` — so a refused revocation rolls the whole reduction back and refunds nothing |
| `RegistrationPaymentStatusChanged` | The independent payment status field moves | `registration_id`, `brand_id`, `previous_status`, `status`, `changed_at` |
| `QuotaExhausted` | The last unit of a quota is consumed | `quota_id`, `event_id`, `brand_id`, `exhausted_at` |
| `QuotaReleased` | Units return to a quota after cancellation or expiry | `quota_id`, `released_units`, `released_at` |
| `EntryConditionCreated` / `EntryConditionUpdated` / `EntryConditionArchived` | An operator defines, changes or archives an entry condition. All three are `AuditableEvent` — binding a fare to a requirement is a privileged act | `entry_condition_id`, `brand_id`, `key`, `name`, `verification` |
| `RegistrationTypeEntryConditionsChanged` | The set of conditions a type demands changed. A **full state**, not a delta, and nothing retroactive follows from it (D-REG-19) | `registration_type_id`, `brand_id`, `entry_condition_ids` (in render order) |
| `RegistrationEntryConditionAsserted` | A registrant declared that they meet a condition — one per condition the type demanded at submission | `assertion_id`, `registration_id`, `entry_condition_id`, `entry_condition_key`, `brand_id`, `subject_user_id`, `verification`, `asserted_at` |
| `RegistrationEntryConditionDecided` | Somebody verified, refused or waived a declaration, at the console or at the door | `assertion_id`, `registration_id`, `entry_condition_key`, `brand_id`, `state`, `decided_by_user_id`, `decided_via`, `reason_code`, `decided_at` |
| `RegistrationConsentGiven` | A registrant accepted the legal texts on the registration form (D-CPL-10) — Registration's half of the declaration contract, beside Commerce's `CheckoutConsentGiven` | `brand_id`, `subject_id`, `capture_context`, `accepted_at`, `binding_context` (an opaque bag of scalars this module builds and never interprets) |
| `RegistrationOwnershipAnnounced` | `registration:announce-ownership` replays it for every registration (design doc §13, 2026-09-11 amendment) | `registration_id`, `brand_id`, `registrant_user_id` — a registration's buyer, restated for backfill only — never re-emits `RegistrationConfirmed`'s mail-triggering payload |
| `RegistrationStandingAnnounced` | `registration:announce-standing` replays it for every registration (competition design §5.1, final review fix wave B) | `registration_id`, `event_id`, `brand_id`, `registrant_user_id`, `confirmed` (the status is `confirmed` now), and since #329 the trailing optional `registration_type_id`, `registration_type_name` and `status` (the `RegistrationStatus` value) — restated for backfill only, never auditable, and only a projection listens; Competition's eligibility read model is the first, Admission's `admission_registration_summaries` the second |

## Consumes

Events from other modules that this module listens to, and the read models it
maintains from them.

| Event | Owning module | Why |
|---|---|---|
| `OrderPaid` | Commerce | The decisive input for `confirmation_gate: on_payment` on a **direct** order (`settles_type` other than `cart`) — set payment status to paid and, only if the gate says so, confirm the registration (ADR-0006). Approval stays a precondition: on an `approval: required` type whose payment lands before review, the payment is recorded but confirmation waits for `ApproveRegistration`. A `settles_type: 'cart'` order no longer confirms from this event alone — see `OrderLineSettled` |
| `OrderLineSettled` (ADR-0047 point 4, Task 11) | Commerce | The counterpart of `OrderPaid` for a cart checkout, whose order settles a mix of products and registrations that `OrderPaid` alone cannot tell apart: a `kind: 'registration'` line runs the same `RecordOrderPaidForRegistration` `OrderPaid` does, keyed by the line's own `ref_id`; a `kind: 'product'` line is Commerce's own business and is ignored |
| `OrderSettlementDeferred`, `OrderLineSettlementDeferred` (ADR-0071) | Commerce | Records `settlement_deferred_via` (`bank_transfer` \| `on_site`) and, beside it, `settlement_deferred_due_on` (the event's `dueOn`, so an announcement made on approval still carries the day; a new start replaces it, #614), and clears `cart_hold_expires_at`; `status` and `payment_status` stay. A direct order through the order-level event, a cart order's `registration` lines through the per-line twin. Announces `RegistrationAwaitingDeferredSettlement` once, for a not-yet-confirmed registration whose approval is satisfied. `OrderPaid` still confirms; `CancelRegistration` clears both fields |
| `PaymentReceived`, `InvoiceOverdue` (proposed) | Commerce | Keep the payment status of invoice-settled registrations current without touching their confirmation status |
| `PaymentReversed`, `OrderLineReversed` (ADR-0057 point 5) | Commerce | Settled money left again — a Rücklastschrift, a lost dispute, an external refund. `payment_status` goes back to `pending` and `RegistrationPaymentStatusChanged` says so, while `status` stays `confirmed` and the quota stays held: ADR-0005's two independent fields exist for exactly this, and a bank error two days before the event does not throw a confirmed person out. The per-line event is a cart order's, exactly as `OrderLineSettled` is to `OrderPaid`. Registration never reads a reversal row |
| `OrderCancelled`, `OrderLineCancelled`, `OrderRefunded` (ADR-0057 point 5) | Commerce | The order no longer stands at all, so the contractual act ends too: `OrderCancelled` with reason `reversal_unpaid` (the repayment deadline passed and Commerce's sweep cancelled) cancels through `CancelRegistration` with reason `payment_reversed`, and `OrderRefunded` with `whole: true` does the same with reason `order_refunded` — the gap ADR-0037 left open. `OrderLineCancelled` is the per-line counterpart for a cart order, whose own `OrderCancelled` cannot say which lines it undid, exactly as `OrderLineSettled` is to `OrderPaid`. `CancelRegistrationOnOrderLineCancelled` now maps two reasons — `reversal_unpaid` to `payment_reversed` and `order_refunded` (a cart order's whole refund) to `order_refunded` — the same codes the order-level listener writes, so the audit column does not depend on which kind of order paid. Either way the quota is released and the waitlist promotes. Any other cancellation reason — except `payment_window_expired` and `registration_cancelled`, which the next row governs — a `product` line, and a partial refund leave the registration standing |
| `OrderCancelled`, `OrderLineCancelled` with `payment_window_expired` (ADR-0081) | Commerce | The payable lapsed. A **confirmed** registration stays confirmed: `payable_lapsed_at` is stamped (cart line or legacy direct order) and the registrant can pay again with "Pay now" (`POST /my/registrations/{id}/pay`, `RequestSettlementAgain`), which clears it. A provisional registration is cancelled. Commerce allows one payable per registration. Cancelling or rejecting a registration withdraws its open payable (`registration_cancelled`). |
| `RegistrationLinePlacedInCart` | Commerce | #210: every `instant` settlement becomes a cart line instead of an order, on every brand (ADR-0047 point 3 as amended by ADR-0080). `RecordCartHoldOnLinePlaced` stamps `registrations.cart_hold_expires_at` from the event so the confirmation mail can name the cart and its reservation without reading `cart_lines` (ADR-0004) |
| `CartLineExpired`, `CartLineRemoved` | Commerce | ADR-0047 point 3: a registration-kind cart line that dies — its twenty-minute reservation lapsed, or the person removed it and let #219's undo window close — cancels the still-pending registration it was holding and releases whatever quota units it consumed, through the existing `CancelRegistration`. The reason comes from the trigger (#220, `Enums\CartHoldEnded`): `CartLineExpired` writes `cart_expired`, `CartLineRemoved` writes `cart_line_removed`, and the cancellation mail says the buyer removed it rather than that it expired. Guarded on `payment_status: pending`, not already cancelled — and, since #211, **not `confirmed`**: a confirmed registration whose immediate payment sat in the cart is left standing (ADR-0057 point 5), logged, and counted as `confirmed_registrations_kept_total`; submitted and approved ones expire as before. Only a `registration`-kind line concerns this module; a `product` line is Commerce's own business |
| `UserProfileUpdated` | Identity | Maintain the registrant read model (`Models\Registrant`: display name, contact, and — ADR-0064 §6 — `username` and `listed`, the handle a name on the attendee list is and the person's opt-in to be named there) used in registration lists and by `Attendees\PublicAttendees` |
| `EventAttendeeListPolicyChanged` | Event | Project the per-event attendee-list switch onto `EventSummary.attendee_list_visibility` (`off`/`members`/`public`, ADR-0064): the `event.landing` card `registration/EventAttendees` and `GET /events/{slug}/attendees` show the count under the switch alone and names only with the registrant's opt-in — confirmed registrations, one entry per person, username only, profile link only where Community is active |
| `AdmissionIssued`, `AdmissionHolderAssigned`, `AdmissionHolderUnassigned`, `AdmissionRevoked`, `AdmissionOwnershipAnnounced` | Admission | #682, ADR-0064 amendment: maintain `Models\HeldTicket` (`registration_held_tickets`, projected by `Listeners\ProjectHeldTicket`): one row per `issued` or `assigned` admission of a registration, with its holder (null while nobody is). A revoked or expired admission has no row; a crew admission (no registration) is never projected. `Attendees\PublicAttendees` reads it: the public count is each person holding a live ticket of a confirmed registration once, plus each ticket nobody holds yet, and a name goes only to a holder who opted in themselves. The migration backfills from `admissions` once; `admission:announce-ownership` repairs drift. `MoveRegistrationDataOnAccountsMerged` moves the holder column |
| `UserAnonymizationRequested` (proposed) | Compliance | Hand the request to this module's `src/Gdpr/` handler |
| `EventCreated`, `EventDetailsUpdated`, `EventAnnounced`, `EventPublished`, `EventArchived`, `EventRescheduled`, `VenueAssigned`, `VenueUpdated`, `VenueUnassigned` | Event | Maintain the event read model (`Models\EventSummary`, projected by `Listeners\ProjectEventSummary`) behind the type editor's event picker and behind `/shop`: name, slug, `visibility`, `public_since` (set by `EventAnnounced`/`EventPublished`, never cleared), `archived_at`, and — design doc §13, 2026-09-11 amendment — `starts_at`/`ends_at`/`timezone` and the primary venue's `venue_label`/`venue_id`, feeding the confirmation mail's calendar attachment (`Konventix\Platform\Calendar\CalendarFile`) without this module ever importing Event, and `banner_media_id` (#292, carried by `EventCreated`/`EventDetailsUpdated`, null clears it) which heads every lifecycle mail. Together `public_since IS NOT NULL AND visibility = 'public' AND archived_at IS NULL` is `Event::scopeListedPublicly()` — the rule a *listing* surface owes, stricter than `isVisibleOnLanding()` — which is what keeps a draft, an unlisted or an archived event's offers off `/shop` (#240). `EventUnpublished` is deliberately **not** projected: it returns the event to `Announced`, where its landing page still sells. `EventDetailsUpdated` carries no times and `EventRescheduled` carries no name/slug, so each patches only its own fields — neither erases what the other set — and, unlike Admission's copy of this same table, `handleRescheduled()` here never creates a row: Registration is a Core module, so every event already has one from `handleCreated()` by the time any reschedule can reach it. Only the *primary* venue is projected (`VenueAssigned.isPrimary`); `VenueUpdated` (no `eventId`) patches every row pointing at the renamed venue, and `VenueUnassigned` clears `venue_label`/`venue_id` only when it names the venue this row currently points at |
| `ResourceBookingReleased` (proposed) | Resources | Release the matching resource claim when a booking is given up upstream |
| `PlaceSupplyChanged` (design §12b, #282) | Resources | A category's bookable supply moved for a reason that is not a sale — blocked/unblocked, or reserved for or released from the organisation. Publishing or unpublishing a plan does **not** fire this event (#282 correction, §13 of the design doc) — a plan's publish state is not a supply move, and treating it as one could zero out sales already recorded. `AdjustQuotaOnPlaceSupplyChanged` finds the quota whose `resource_type_id` matches the payload's category and reuses `ConsumesQuotas`/`ReleasesQuotas`' own per-quota consume/release (same lock, same `QuotaExhausted`/`QuotaReleased` emission), brand taken from the payload rather than ambient context, idempotent per `changeId` (`quota_supply_change_receipts`), a no-op when no quota names the category |

## Capabilities

Declared in `src/Enums/Permission.php`. Roles that grant them are per-brand
data, not code (ADR-0013).

The catalog covers: viewing registrations, managing `RegistrationType`
definitions, managing quotas, approving and rejecting submissions, cancelling
registrations, reducing a confirmed registration's quantity (D-REG-15),
defining entry conditions and judging a declaration of one (D-REG-24 —
`ManageEntryConditions` and `VerifyEntryConditions`, two capabilities because
writing the terms of an offer and judging a document are different jobs;
only the judging one is part of `registration.desk`), issuing invitation
tokens, and exporting registration lists.
Registration never references another module's `Permission` enum.

**Authorization is ADR-0015 (spec 2026-10-05 Part D; step-2 addendum 2026-10-18).** Writes are authorizing Actions reached through `ActionDispatcher`; reads are `Query` classes under `Queries/`. A person's own reads (`MyRegistrationsQuery`, `MyWaitlistOfferQuery`, `ReachableRegistrationTypeQuery`) declare `Capability::Authenticated` and keep to the person's rows — another person's registration, its pay action or waitlist offer answers 404; the public attendee list reads as `registration:public`. Console Queries narrow to the console brands, and a console write finds its row through `RegistrationsQuery` before its own capability is checked. `ConfirmRegistration` and the Actions behind Commerce's payment, cancellation and cart events and the waitlist are inner Actions only the system may dispatch (`SystemOnly`); `CancelRegistration` is also the console's cancel. The two emit-only settlement services live in `Settlement/` (`RequestSettlement`, `AnnounceAwaitingDeferredSettlement`). Background work runs as named system actors: `registration:order-paid`, `registration:order-deferred`, `registration:payment-reversed`, `registration:order-undone`, `registration:cart-line-gone`, `registration:waitlist-promote`, `registration:door-verification` and `registration:expire-waitlist-offers`. The CSV export records its audit row in `ExportRegistrations`, the quantity reduction in `ReduceRegistrationQuantity` after its transaction commits. `UpdateBillingParty` is gone (it had no caller). The app-wide guard (`tests/Unit/ArchitectureTest.php`) walks every module, this one included; there is no module list.

## Entry conditions, end to end (ADR-0066, round 4 Task 31)

The surfaces the model of §"Owns" is reached through:

- **Console** — `/admin/entry-conditions` (index, editor, archive) behind
  `registration.manage-entry-conditions`. The editor carries a character
  budget on the assertion text and a live preview rendering the registrant's
  own checkbox component, and states that `operator_checked` is advisory: it
  fills a worklist and never gates a confirmation, for which the axis is
  `approval: required` on the type (D-REG-22).
- **Type editor** — an *Entry conditions* card beside Grants: an ordered
  multi-select with each condition's assertion text inline, plus the optional
  `alternative_registration_type_id` pointer. `entryConditions` is **not**
  one of `GuardsTypeConfiguration::frozenAxes()` (D-REG-19); saving emits
  `RegistrationTypeEntryConditionsChanged`, and on a type that has
  registrations the card warns first, naming how many of them a newly added
  condition leaves *not asserted* and how many historic declarations a
  removal leaves standing.
- **Public form** — `RegistrationFormData` carries
  `entryConditions: list<PublicEntryConditionData>` and the alternative
  type's id and name. One required checkbox per condition, the assertion text
  verbatim in a real `<label>`, the document hint via `aria-describedby`
  (ADR-0055, ADR-0008). `SubmitRegistrationData` gains
  `acceptedEntryConditionIds` and `acceptedLegalTexts`.
- **Submission** — `SubmitRegistration::guardEntryConditions()`, per type and
  beside `guardBillingParty()`: a missing declaration is a 422 keyed
  `entryConditions.{id}`, rendered beside the "buy the regular ticket
  instead" link where the type names an alternative (D-REG-21). Inside the
  existing transaction it writes one assertion per declared condition with
  both snapshots, emits one `RegistrationEntryConditionAsserted` each and one
  `RegistrationConsentGiven` carrying the binding context. A **waitlist
  conversion writes none**: the queue holds a billing snapshot, not a
  declaration, so its registration shows *not asserted* like any condition
  added after the fact.
- **Verification** — `Actions\DecideEntryConditionAssertion` (verify / refuse
  / waive, bounded `reason_code`, `decided_via`) behind
  `registration.verify-entry-conditions`, emitting
  `RegistrationEntryConditionDecided`. The registration detail
  (`/admin/registrations/{registration}`) lists declarations, *not asserted*
  rows for conditions added later and *no longer required* rows for
  conditions since removed; the registrations index gains an entry-condition
  state filter which is the `operator_checked` worklist. Every decision is
  advisory: a refusal records a fact and never cancels, revokes or reaches
  Commerce.
- **Privacy** — `Gdpr\RegistrationGdprHandler` exports assertions as
  `{condition name, asserted text, asserted_at, state, decided_at}` — the
  snapshot, never the condition's current wording — and anonymizes
  `subject_user_id`/`decided_by_user_id` with the registration, keeping the
  tombstone, idempotently. `Listeners\PruneEntryConditionAssertions`
  discharges the retention rule `registration.entry-condition-assertions` on
  the registration's own `EventConcluded` clock (D-REG-23), never the
  ten-year bookkeeping floor. An assertion reaches no attendee list
  (ADR-0064), no public profile and no export that is not the subject's own.

## Observability

`Metrics\RegistrationMetrics` (ADR-0059, ADR-0066 §10):
`entry_condition_assertions_total{brand, verification}` and
`entry_condition_decisions_total{brand, state, source}`, recorded by
`Listeners\Metrics\RecordEntryConditionMetrics` on this module's own events.
The condition's `key` rides on both events and is **never** a label: an
operator-defined key is unbounded cardinality (T-11). Both feed the *Consent
and conditions* row of the platform dashboard, and the second one feeds
`KonventixEntryConditionRefusalsAtDoor`.

## Console dashboard

Three cards on the console start page (step-2 addendum §4), each behind a Query with `registration.view-registrations` (the last two share one). **Tickets of the next event** (live, next-event zone, `TicketAvailabilityQuery`): per brand its next event — Event answers through Platform's `Dashboard\EventTimeline` — and every ticket type's units sold (submitted, approved, confirmed) against its tightest quota, read by `Stats\EventRegistrationStats`, the same reader as the event desk's stats card; no event-wide total, because shared quotas would count twice. **Confirmed tickets** (trends, cached five minutes, `ConfirmedTicketsQuery`): confirmed units per day or week by `confirmed_at` in the dashboard's zone, stacked by brand, over the `(brand_id, confirmed_at)` index; a cancellation drops out of its old bucket, a reduction counts what is left. **Sales curve** (trends, cached; the same `ConfirmedTicketsQuery` as the card above, narrowed per event by `Dashboard\SalesCurves`): for one picked brand, cumulative confirmed units of the next event and of the event before it by days before the start day (0 = start day, in the brand's zone; later sales count on day 0, sales more than a year ahead fold into the first point). The next-event and checked-in cards follow the event's lifecycle state, so organisers must press Start and Conclude: an event never started shows no check-ins, and one never concluded stays "next".

## Mail

ADR-0048 point 3: the module that owns an event owns its mail — every key
below is a Registration listener on Registration's own event, calling
Messaging's `SendMessage` (never a Messaging-owned trigger). The five
lifecycle keys share one payload, `Data\RegistrationMailData`, built by the
shared `Mail\RegistrationMailer`; `nextStep`, `reason` and `cancelReason`
ride as codes rather than precomputed sentences, since `SendMessage`
resolves the recipient's locale only when it actually sends — a
PHP-computed German sentence would be wrong for an `en` recipient. Every
template's body branches on those codes with whitespace-safe
`@if`/`@elseif` (`.ai/rules/app-modules-src.md`); nothing else about a body
is conditional. No key here declares a topic — these are the record of a
contractual act's own lifecycle, not a notification a recipient can mute.

| Key | Trigger | Recipient | Topic |
|---|---|---|---|
| `registration.waitlist-offer` | `PromoteFromWaitlist::notify()` when a waitlist entry is offered a freed quota unit (D-REG-12) | The waitlisted registrant (`registrant_user_id`) | — |
| `registration.submitted` | `Listeners\MailOnRegistrationSubmitted` on `RegistrationSubmitted` — skipped when the type auto-confirms at submission (`approval: none`, `confirmation_gate: on_submit`): `RegistrationConfirmed` fires in the same request and `registration.confirmed` is already the receipt | The registrant | — |
| `registration.approved` | `Listeners\MailOnRegistrationApproved` on `RegistrationApproved` | The registrant | — |
| `registration.rejected` | `Listeners\MailOnRegistrationRejected` on `RegistrationRejected` | The registrant | — |
| `registration.confirmed` | `Listeners\MailOnRegistrationConfirmed` on `RegistrationConfirmed` | The registrant | — |
| `registration.cancelled` | `Listeners\MailOnRegistrationCancelled` on `RegistrationCancelled` | The registrant | — |
| `registration.quantity-reduced` | `Listeners\MailOnRegistrationQuantityReduced` on `RegistrationQuantityReduced` (D-REG-15) — the one lifecycle mail whose subject is not an end state, so it names what remains as well as what went | The registrant | — |

An `on_approval`-gated type still sends both `registration.approved` and
`registration.confirmed` for the same approval — two mails in one request
by design, since they say different things (a reviewer's decision, then the
entitlement itself), unlike the on-submit case above where both mails would
say the same thing.

## Activation

**Core tier: always active.** Every brand needs Registration, so no Pennant
feature gates it and none should be introduced — a brand without registration
has no event business. The module still self-registers routes, policies,
listeners, navigation, and its GDPR exporter through
`RegistrationServiceProvider` at boot like any other module (ADR-0003);
"always active" describes the request-time gate, not the registration step.

Registration is also the module a brand configures first: types and quotas must
exist before Admission, Commerce, or Resources have anything to work on.

## Row tickets (0.35.0 — ADR-0090)

Decision log Round 12 (D-REG-27 … D-REG-31), design
`docs/superpowers/specs/2026-10-22-row-tickets-design.md` §5, slices #611
and #612. #611 built the grant and its guards, the seat units with their
ledger, the indivisibility, the waitlist refusal and the figures; #612 the row
taken at submission (`RowSeating::holdRow()`), the sold-out state of the form
and the block and the deadlock answer.

- **The row grant** (D-REG-27, D-REG-29). A `seating` grant with
  `rowSeatsMin`/`rowSeatsMax` (trailing `row_seats_min`/`row_seats_max` in
  `RegistrationConfirmed`'s and `RegistrationAmended`'s grants) beside N
  admission grants: one whole row of that size for N people. Allowed only with
  `rowSeatsMin` at least the type's admissions, `seatingMode: pick`, one row
  per registration (`max_quantity_per_registration` null) and any settlement
  but `external`, with or without approval. A pending application, invoice,
  bank transfer or payment at the entrance keeps the row with no clock; rejection,
  withdrawal or an operator's hand cancellation of the unpaid order
  (`cancelled_unpaid`, ADR-0071) cancels the registration and releases the row
  and its units; frozen with the other
  grants once the type has sold.
- **Seat units** (D-REG-28). `registrations.quota_units` (null means
  `quantity`) is what a registration holds on every quota of its type and what
  every release path gives back. A row submission asks Resources for a row
  through `Platform\Seating\RowSeating::holdRow()` inside its transaction —
  none is the sold-out refusal, and a row type never waitlists — and consumes
  the row's seat count last (#454). Registration binds
  `Platform\Seating\SeatUnitLedger`, which moves a registration's units to a
  new seat count (a row switch, a re-taken row), refusing a growth a quota
  cannot take, idempotent per change. A row ticket's capacity figures count
  its seats (the ticket-stats block sums `quota_units`), its people figures its
  admissions — the console says "1 row · 6 people · 10 seats". The public
  attendee count is ADR-0064's, as amended by #682: live tickets, so a row of
  ten counts ten people or open tickets, not one purchase.
- **Indivisible** (D-REG-30). `ReduceRegistrationQuantity` and
  `AmendRegistration` refuse a row registration; it is cancelled whole.
- **As built (#611).** The guards (`GuardsSeatingGrants::guardRowGrant()`)
  refuse at the field the organiser fixes — `grants.N.rowSeatsMin`,
  `grants.N.rowSeatsMax`, `grants.N.seatingMode`, `grants.N.quantity`,
  `maxQuantityPerRegistration`, `settlement` — and also refuse a row grant
  without any admission grant (`grants`) and row bounds on a grant that is not
  `seating`; an amendment never adds a row grant. `Registration::quotaUnits()`
  is the one reader of the units, and `SubmitRegistration` already consumes
  them. The ledger (`Actions\AdjustRegistrationSeatUnits`, dispatched as
  `registration:seat-units` by `Seating\RegistrationSeatUnitLedger`) locks the
  registration, then the quotas in id order; growth is one conditional UPDATE
  per quota inside its own savepoint, shrinking releases one unit per
  `QuotaReleased` (one waitlist offer each, as `ReduceRegistrationQuantity`),
  a cancelled or rejected registration is `not_holding`, and the receipt
  (`registration_seat_unit_receipts`, keyed on the `changeId`) is read under
  the registration's lock. A row reduction or amendment throws
  `RowTicketIndivisibleException` (`row_ticket_indivisible`); `JoinWaitlist`
  answers a row type with the `quantity` error "No row for this ticket is free
  any more". The console's figures are `RowTicketFiguresData` (`rows`,
  `people` = admissions per row, `seats`) on the event desk's stats rows and
  the dashboard's tickets card.
- **As built (#612).** `SubmitRegistration` asks `RowSeating::holdRow()`
  right after the registration row exists, before `RegistrationSubmitted`, the
  coupon reservation, the settlement request and the confirmation: the
  request carries the grant's categories and range, `clocked` for an
  `instant` type without approval (the hold expires after
  `resources.row_hold_minutes` unless the payment comes) and
  `awaitingApproval` for a type with `approval: required` (no clock); an
  invoice type holds without a clock too. Null is the `quantity` form error
  "No row for this ticket is free any more" and the whole submission rolls
  back; the answer's seat count is stored as `quota_units` and consumed on
  every quota last, as before. A quota with less left than the grant's
  smallest row refuses the same way before any row is locked, and a refusal
  of the final consumption ("only N left" or exhausted) is turned into the
  same error — a row type never sees the waitlist. A free or `on_submit` type
  confirms in the submission, so the row is confirmed there too; payment
  (`BookPayment`, the PSP webhook) and the deferral
  (`RegistrationAwaitingDeferredSettlement`, bank transfer or the entrance)
  confirm it in Resources; rejection, withdrawal, the cart line's end and an
  operator's `cancelled_unpaid` release it with `quota_units`, all through the
  existing paths. A deadlock or serialisation failure while the row is taken
  aborts the submission: `RegistrationController::store()` answers a row type
  with the `quantity` error "The row could not be reserved — please try
  again" (no retry in place — the synchronous listeners already ran); any
  other type rethrows. `RegistrationFormData::$rowSoldOut` (recomputed per
  request like `maxQuantity`) and the ticket-stats snapshot's `rowSoldOut`
  ask `RowSeating::fittingRows()`: a row type with no completely empty
  fitting row reads sold out on the form (`Register.vue`, submit disabled) and
  in the block, whatever its quota still counts.

## Payment methods per ticket type (0.35.0 — ADR-0091)

Decision log Round 12 (D-REG-32, D-COM-36 … D-COM-39), design
`docs/superpowers/specs/2026-10-22-payment-methods-design.md` §3. The type's
list, its default, the derived settlement and the payload are built (#616),
and so is the invoice chosen at checkout (#619).

- `registration_types.payment_methods` (keys of
  `Platform\Pricing\PaymentMethodKeys`: Commerce's connectable providers
  plus `invoice`, kept in that order; **empty = every account the brand
  offers, not invoice**) and `default_payment_method` (null leaves it to the
  brand, #617), validated by `RegistrationTypeData` (each key once, from the
  vocabulary) and `GuardsTypeConfiguration` (the default is one of the list;
  with an empty list one of the accounts, never invoice). A type nobody pays
  through the platform (`free`, `external`) stores neither. Not frozen:
  `UpdateRegistrationType` accepts a new list or default on a sold type, and
  the change reaches the requests after it, never a line already in a cart.
- **The settlement axis** in the editor reads *free / paid / external*
  (`RegistrationTypePaymentCard`); "paid" shows the method picker (an
  unconnected method can be ticked and says so), the default and, while
  invoice is ticked, `terms_days`, and is sent as `instant`. `settlement` is
  derived on save (`RegistrationTypeData::storedSettlement()`): a paid list
  of exactly `[invoice]` stores `invoice` — today's invoice type, unchanged:
  billing party on the form, direct order, Rechnung with `terms_days`,
  dunning — and any other paid list stores `instant`. A caller that names a
  settlement and no list (seeders, the import, the token API, older forms)
  keeps its meaning: `invoice` alone is `[invoice]`
  (`RegistrationSettlement::paymentMethodsOf()`). Once a type has sold, a
  list that would move it between invoice only and a cart type is refused on
  `paymentMethods`, as the settlement change it is. The migration gave every
  `invoice` type `["invoice"]` and every other type `[]`.
- The options come from `Platform\Pricing\PaymentMethodCatalogue` (Commerce
  binds it; the default lists the bare keys), through
  `Lookups\RegistrationTypeEditorOptions::paymentMethods()`; Registration
  reads no Commerce table.
- `RegistrationSettlementRequested` carries trailing `paymentMethods` and
  `defaultPaymentMethod`, set by `RequestSettlement` from
  `RegistrationType::allowedPaymentMethods()` at every request (submission,
  confirmation, waitlist conversion, amendment, "Pay now"); an empty list
  travels as null.
- An invoice chosen at checkout (#619) reaches Registration as a deferred
  settlement: `OrderSettlementDeferred` / `OrderLineSettlementDeferred` with
  `provider = invoice` and a null `settlement_account_id` (which nothing here
  reads) go through `RecordDeferredSettlementForRegistration` as a transfer
  does — `settlement_deferred_via = invoice`, the cart hold cleared,
  `RegistrationAwaitingDeferredSettlement` announced once approval no longer
  stands in the way — and the type's gate decides when the registration
  confirms: `on_payment` with the booked payment (`OrderPaid` /
  `OrderLineSettled`), `on_submit` and `on_approval` as before. A row
  ticket's row, held on the clock at submission for an `instant` type, is
  confirmed without one on the awaiting event (ADR-0090) and released only
  by a person's cancellation. An invoice-only type keeps its direct order
  and its billing party on the form, unchanged.

## Abandoned checkouts (0.37.0 — ADR-0094)

No `registration.submitted` before an instant payment, no
`registration.cancelled` for a never-paid registration the cart ended, those
registrations hidden from the lists by default, and purged after 30 days
(`RegistrationPurged`, which the projections answer). See ADR-0094 and decision
log Round 20 (D-CHK-03 … D-CHK-06).

## Console search (0.41.0 — ADR-0099)

Registrations, types, quotas and entry conditions are searchable from the console (#677, `Search/`): each source reads its list's own Query under that list's capability, a registration is found by what the list searches (`MatchesRegistrations`, shared with the list) and is `personal`, and abandoned checkouts stay out as on the list.

## Crew seats (0.45.4 — #803, D-CRW-12..15)

A crew ticket is an admission with no registration, so a crew member's seat is a free, system-managed registration. Staffing's `CrewSeatGranted` makes `Actions\GrantCrewSeat` ensure one type per event and category ("Crew-Sitzplatz · <category>", `registration_types.crew_seat_resource_type_id`: `invite_only`, free, no quota, no admission grant, one `seating` grant of 1, `pick`) and a confirmed registration of it for the person, written like an import and inside the import context so nobody is mailed (`registration:crew-seat`). A changed category cancels the old registration; `CrewSeatRevoked` cancels it through `Actions\RevokeCrewSeat` (`registration:crew-seat-revoke`), which releases the place. Idempotent per person. The type does not occupy capacity (`RegistrationType::occupiesCapacity()`), so the public ticket stats and the console's registration figures leave it and its registrations out; `PublicOffers` never lists an invite-only type.

## Open questions

1. ~~**Where the price lives.**~~ **Settled by ADR-0017:** `RegistrationType`
   carries the price declaration as a value object (net amount, tax rate,
   net-vs-gross display); Commerce computes and snapshots. A future catalogue
   would project into the value object, not replace it.
2. ~~**Invitation tokens vs. vouchers.** Registration's invitation tokens gate
   access to an `invite_only` type; Commerce's vouchers change a price. The
   exhibitor example in ADR-0005 (ten visitor admissions handed out as voucher
   codes) sits between the two — decide which module issues those codes.~~
   **Decision log Round 6 (D-COM-02):** Registration owns invitation tokens
   (access); Commerce owns vouchers (price). Exhibitor visitor codes are
   invitation tokens granting a free type — Registration issues them.
3. **Quota composition — partially settled.** Multiple quotas per
   `RegistrationType` via the `registration_type_quota` pivot is shipped
   (`SubmitRegistration::consumeQuotas()`); **shared pools referenced by
   several types are the model** — a quota is not scoped to one type. ~~Still
   open: how a registration consuming several quotas behaves when only one of
   them is exhausted (all-or-nothing today, see `TODO.md`).~~ **Decision log
   Round 7 (D-REG-12):** all-or-nothing across a type's quotas — any
   exhaustion waitlists the whole submission. FIFO promotion on
   `QuotaReleased` with time-limited offers (48h default); entry states
   queued → offered → converted/expired/withdrawn.
4. ~~**Waiting lists.** Whether an exhausted quota produces a waiting-list
   entry in this module, or whether waiting lists are a separate concept.~~
   **Decision log Round 6 (D-REG-04, user override):** a Registration-owned
   waitlist ships at release — quota exhaustion produces a waitlist entry
   here. Resources has no queue of its own and points at this one.
5. ~~**Deferred attendee data.** For group and B2B registrations the N people
   are unknown at submission time. Which module holds the unassigned-admission
   placeholder — Registration or Admission — and when the names are
   collected.~~ **Settled by ADR-0032:** Admission holds the holder-less
   placeholders, issued on confirmation; names attach later via claim links.
   Registration still owns the grant count that produces them.
6. ~~**Amendment.** Adding admissions to an already-confirmed registration, or
   changing its type, without cancelling and re-creating it, including the
   effect on an invoice that has already been issued.~~ **Settled by ADR-0036
   (decision log Round 7, D-REG-10):** delta orders — added grants create a
   new order/invoice against the same registration; the original invoice is
   never touched. Type changes stay cancel-and-recreate.
7. ~~**Transfer.** Whether a Registration may change its invoice recipient
   after confirmation.~~ **Settled by ADR-0036 (decision log Round 7,
   D-REG-11):** the billing party is editable until the first invoice is
   issued and frozen after; a post-invoice change is a capability-gated
   credit-note + re-issue flow.
