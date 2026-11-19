# Decision log — spec-out session

Running record of decisions taken in the spec-out session against
`docs/inventory/*.md`. Each entry names the option chosen. Where a decision is
architectural it graduates to an ADR and this log points at it; where it is a
modelling detail it graduates to the owning module's `SPEC.md`.

**Status legend:** `decided` — chosen, not yet written up · `adr` — written up as
an ADR · `spec` — written into the module SPEC · `open` — not yet asked.

## Policy engine

| ID | Decision | Chosen | Status |
|---|---|---|---|
| PE-1 | Authorization mechanism | **Authorizing Actions for writes, Query objects for reads.** If it changes state it is an Action; if it only reads it is a Query. | adr → ADR-0015 |
| PE-2 | UI affordances | Per-page explicit `can` props. No global capability map in shared props (lessons #5). | adr → ADR-0015 |
| PE-3 | Cross-brand response | 404 by default; 403 only for actors holding an operator-level cross-brand capability. | adr → ADR-0015 |
| PE-4 | Denial audit | Denied Actions are audited by Compliance; denied Queries are not. | adr → ADR-0015 |
| PE-5 | Transaction ownership | `DB::transaction` stays inside the Action. The dispatcher does not own transactions. | adr → ADR-0015 |
| PE-6 | Privileged execution | Explicit `SystemActor`, passed at the call site. Nullable actor is not permitted. | adr → ADR-0015 |

## Round 1 — foundational

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-IDP-01 | Account scope | **Global account per operator + per-brand membership rows**, with brand-filtered admin views from day one. Driven by Art. 17 erasure being owed operator-wide. | adr → ADR-0016 |
| D-COM-01 | Price ownership | **Registration declares, Commerce calculates.** `RegistrationType` carries a price declaration value object; Commerce computes totals, tax and rounding and snapshots onto the order. | adr → ADR-0017 |
| D-COM-08 | Door payment | **Door is a Commerce POS.** Separate, separately authorized POS screen; payment → `OrderPaid` → confirmation → admission → scan. No combined endpoint. | adr → ADR-0018 |
| D-CMP-01 | LanBrackets | **Absorb into Competition.** Supersedes ADR-0012's "remains external, integrated via webhooks". | adr → ADR-0019 |

### D-IDN-01 amended (2026-08-19): Steam only

Round 7 recorded Steam + Google + Discord. That is now **Steam alone**, with
ordinary email/password signup and login as the other — and universal — way
into an account.

Google and Discord are **dropped, not deferred**. Nothing is waiting on them;
if either is wanted later it is a new decision, and the `SocialProvider`
contract exists so that decision costs a driver class and a line of
registration rather than a rewrite.

What the narrowing changed in the build:

- **No per-brand credentials.** Steam is OpenID 2.0: no app registration, no
  client id, no secret. The ADR-0028 pattern (encrypted per-brand rows) that
  Google and Discord would each have needed is not required at all — a brand's
  own domain is the entire configuration. The one optional credential is a
  Steam Web API key, for display name and avatar.
- **We supply the CSRF nonce.** OpenID 2.0 has no OAuth `state` parameter, so
  the driver is stateless and the protection against account-linking CSRF is
  ours: a nonce issued at redirect, carried in the signed `return_to`, and
  consumed once at the callback.
- **`users.password` is nullable.** A Steam-first account genuinely has no
  password; storing an unusable hash instead would be a lie every later "can
  this person log in by mail?" question would have to decode.
- **No auto-linking by email.** Steam asserts no address, so a typed address
  that matches an existing account proves nothing — linking on a match would be
  account takeover by typing.

The contract kept its shape despite one driver: `SocialProvider` is modelled on
the *hardest* case (no email, no profile, no state) so an OAuth2 provider fits
inside it rather than forcing it wider.

### D-IDN-01 amended again (2026-10-19): Steam and Discord

Discord comes back (#533, ADR-0082); Google stays dropped. What it changes
against the first amendment:

- **One credential pair, per operator — still nothing per brand.** Discord is
  OAuth 2.0 and needs an application: its client id and secret come from the
  environment (`DISCORD_CLIENT_ID`, `DISCORD_CLIENT_SECRET`, chart group
  `social`) or are entered in the console and win; the client secret and the Web API key
  are stored encrypted, and no credential is ever shown again.
  Without both, Discord is offered nowhere.
- **Socialite's `state` is the CSRF defence** for Discord, as our nonce is
  for Steam.
- **Discord's address only pre-fills.** It is not trusted as verified and
  never links to an existing account — "no auto-linking by email" stands.
- **Every provider is switchable** for sign-up, log-in and linking, resolved
  brand → operator → configuration. Steam's defaults keep what it always did.

The contract held: Discord is one driver class and one line of registration.

### Consequences already known

- **D-IDP-01** — email uniqueness becomes operator-global, so every "email already
  taken" path must be made indistinguishable from success ("check your inbox",
  never a validation error). Cascades into D-IDP-02, D-IDP-07, D-IDP-12.
- **D-COM-01** — reverse charge needs the billing party's VAT ID, which
  Registration does not have when a type is configured; the treatment is applied
  in Commerce. Repricing history has no home and is deferred. Gates D-COM-10,
  D-COM-12.
- **D-COM-08** — the operator may briefly see "not yet valid" after taking cash;
  this needs deliberate UX handling. Door payment cannot work in offline mode,
  which constrains D-COM-06.
- **D-CMP-01** — ADR-0012 must be amended, not just supplemented. Deletes
  COMP-F-018 and COMP-F-020, and requirement COMP-F-017 (manual webhook replay)
  disappears with the webhooks.

## Round 2 — Resources model and realtime

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-EVT-01 | Booking time dimension | **Half-open interval `[starts_at, ends_at)` on every booking.** A whole-event booking is a degenerate interval, not a special case. `booking_granularity` on `ResourceType` is a UI hint only. | adr → ADR-0020 |
| D-EVT-02 | No-overlap invariant | **PostgreSQL exclusion constraint**, and the test suite moves off in-memory SQLite onto PostgreSQL. | adr → ADR-0020 |
| D-EVT-11 | Do Agenda and Staffing book? | **No. Plain references.** Agenda items and shifts store a location reference; they do not create `ResourceBooking` rows. | adr → ADR-0020 |
| D-CMM-08 | Realtime transport | **Reverb per brand domain.** No cross-origin problem; websocket isolation is structural rather than enforced in channel authorization. *Revised: one shared Reverb server, one app entry per brand — isolation via per-app credentials; brand domains proxied by Caddy.* | adr → ADR-0021, revised by ADR-0025 |

### Consequences already known

- **D-EVT-02** is a project-wide change: CI needs a PostgreSQL service, tests get
  slower, and the divergence between test and production storage disappears.
- **D-EVT-11 narrows what D-EVT-02 protects.** With Agenda and Staffing holding
  plain references, the exclusion constraint guarantees no double-booking *of
  bookable resources* — seats, booths, devices — but a talk and a shift can still
  claim the same room with nothing noticing. Resources owns contention only for
  things that are booked. See the note below.
- **D-CMM-08** makes operational surface scale with brand count, which is the cost
  curve ADR-0002 exists to avoid. Acceptable while brands are few; revisit if a
  brand becomes cheap enough to create casually.

## Round 3 — satellites, content shape, competition scope

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-EXT-01 | LanHelp's ticket system | **A new `Support` module, post-release (Phase 3).** Owns SupportRequest, replies, assignment. LanHelp's knowledge base becomes a Content type. | adr → ADR-0022 |
| D-EXT-02 | LanShout | **Absorb into Community**; Reverb becomes a deployment role of the one image. LanShout is deleted, not maintained. | adr → ADR-0021 |
| D-CNT-01 | Content model shape | **Core `content_entries` table plus a 1:1 side table per type.** Shared lifecycle in one place, type columns properly typed. | adr → ADR-0023 |
| D-CMP-03 | Competition scope | **Introduce a `Discipline` abstraction now.** A video game is one kind of discipline; a pinball table, a quiz format or a judged contest are others. | adr → ADR-0024 |

### Consequences already known

- **D-EXT-01 raises the module count from 18 to 19.** Support is Pennant-gated and
  Phase 3. The architecture test asserting a provider count must move with it.
- **D-EXT-02 combined with D-CMM-08** (Reverb per brand domain) means the Reverb
  role is instantiated per brand, so deployment topology grows with brand count.
  This is the ADR-0002 cost curve reappearing in the infrastructure layer rather
  than the application layer; worth watching rather than worth reversing now.
- **D-CNT-01** means adding a content type is a migration, not a data row. That is
  the accepted price for keeping type columns non-nullable and constrained.
- **D-CMP-03** gives GameOps a relationship to design: `Discipline` is Competition's,
  and GameOps handles only the disciplines that are video games. This enlarges
  Phase 2 for Competition, which has also just absorbed LanBrackets.

## Note: an interaction worth revisiting

**Now captured inside ADR-0020**, which decides D-EVT-01, D-EVT-02 and D-EVT-11
as one ADR for exactly this reason and states the interaction in its
Consequences. Kept here as the record of where it was first noticed.

D-EVT-02 and D-EVT-11 were decided together and pull against each other. The
exclusion constraint is bought at project-wide cost (Postgres in CI) to make
double-booking structurally impossible; D-EVT-11 then keeps the two modules most
likely to contend for rooms outside the booking system entirely. The constraint
still earns its cost for seats and booths, which is where the money is. But
"which room is free" becomes a question Resources cannot answer, and room
conflicts between programme and crew are undetected by design. If room contention
turns out to matter, revisiting D-EVT-11 is cheaper than revisiting D-EVT-02.

## Round 8 — brand presence (2026-09-07, GitLab #66)

Closes the last question ADR-0016 left cascading, and the four go-live
questions #66 raised about what one operator's brands show and send to a
person who only ever used one of them.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-IDP-02 | Consent scope | **Option A — per brand, captured on first use of that brand.** The "three near-identical policies" objection does not arise because a person only meets brand B's policy set when using brand B. Option C (a scope column on `Policy`) stays reopenable. | adr → ADR-0054 |
| #66-1 | Brand B's events in a brand A account | **No. Presence is the membership**: registrations, admissions, profile pages and consents resolve against the current brand's membership and brand-scoped rows; a cross-brand view is an operator capability (ADR-0015). Already shipped behaviour, now the rule. | adr → ADR-0054 |
| #66-2 | Third profile visibility level | **Per brand** — chosen once on `User`, enforced per brand host (ADR-0052 §3, `ResolvesProfiles`). | adr → ADR-0054 |
| #66-3 | Notification consents | **Channel preferences operator-wide, audiences follow the membership.** Announcement fan-out (#25) is the known exception until it lands; marketing opt-ins per brand. | adr → ADR-0054 |
| #66-4 | Is the shared operator recognisable | **Yes, deliberately.** Imprint, seller line and policies already do it; the auth surfaces name the account and list the sibling brands (#184), and the duplicate-registration mail explains it (#18). | adr → ADR-0054 |

### Consequences already known

- **Rejected on the way:** accounts per brand (ADR-0016's one-way door), one
  email with a password per brand, and an unbranded operator login page —
  the last is SSO across brand domains and stays the shape to build if that
  ever becomes a product goal.
- **No migration.** The ADR records shipped behaviour and a rule for future
  surfaces; the code lands in #184 and #18 (Phase 2) and #25 (Phase 5).

## Round 7 — Phase 2 build-out interview (2026-08-12)

Settles everything the Round 6 gate review left open or deferred "until the
paid-flow build" (which shipped in the settlement-chain iteration), plus the
per-module modelling questions that gate the remaining Phase 2 slices.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-REG-10 | Amendment of confirmed registrations | **Delta orders: added grants create a new order/invoice against the same registration; the original invoice is never touched. Type changes stay cancel-and-recreate.** | adr → ADR-0036 |
| D-REG-11 | Transfer of invoice recipient | **Editable until the first invoice is issued, frozen after; post-invoice change is a capability-gated credit-note + re-issue flow.** | adr → ADR-0036 |
| D-COM-15 | Refunds vs checked-in admissions | **A checked-in admission blocks the refund** (user override of the report-only recommendation). Commerce answers via its own check-in read model fed by Admission events carrying `registration_id` — never by reading Admission tables. | adr → ADR-0037 |
| D-REG-12 | Quota composition + waitlist semantics | **All-or-nothing across a type's quotas; any exhaustion waitlists the whole submission. FIFO promotion on `QuotaReleased` with time-limited offers (48h default); states queued → offered → converted/expired/withdrawn.** | spec (Registration) |
| D-ADM-05 | Badge layout ownership | **Admission owns per-event `BadgeTemplate` entities** (typed layout, media by ULID per ADR-0035, server-rendered PDF via the existing dompdf pipeline). | spec (Admission) |
| D-STF-02 | Team structure | **Flat team list per event with an area tag; no nesting at release.** | spec (Staffing) |
| D-STF-03 | Lead notes | **No free-form person-notes entity at release.** GDPR export = profile, availability, qualifications, assignment history. | spec (Staffing) |
| D-CMP-14 | Team lifetime | **Teams are per event.** Cross-event identity stays Community territory; `predecessor_event_id` enables later roster-import UX. | spec (Competition) |
| D-CNT-08 | Announcement contract | **Content declares intent only** — urgency (`normal`/`urgent`) + audience (`everyone`/`logged-in`) on `AnnouncementPublished`; Messaging alone maps intent to channels/timing (urgent bypasses digests and quiet hours). | spec (Content, Messaging) |
| D-CPL-01 | Infrastructure-record retention | **Compliance-published rules: delivery log 12 months, audit trail 36 months**, enforced by the retention machinery — one place to adjust. | spec (Compliance, Messaging) |
| D-CNT-09 | Content revisions | **No revision history at release.** The audit trail records who published what when. | spec (Content) |
| D-IDN-01 | Social drivers at release | ~~Steam + Google + Discord~~ → ~~Steam only~~ (amended 2026-08-19) → **Steam and Discord**, each switchable for sign-up, log-in and linking per operator and brand (amended 2026-10-19, ADR-0082, see below), via Socialite behind the `SocialProvider` contract. | spec (Identity) |
| D-BATCH-7 | Accepted defaults | **Comments require an account · deactivated-module blocks silently omitted at render, editor shows a warning badge · canonical domain = `is_primary` row · brand tokens standalone, no operator inheritance · in-app notifications filtered at render for inactive modules · GameOps credentials as encrypted per-brand rows (ADR-0028 pattern), provisioning jobs on a dedicated queue with idempotency keys per `MatchScheduled` · resource bookings minute-precision half-open ranges, whole-event as degenerate case · template payload Data changes additive-only, breaking shape ⇒ new template key · ranking/points as typed per-discipline config Data objects.** | spec (various) |

### Consequences already known

- **D-COM-15 orders the build**: refunds cannot ship before Admission's
  check-in chain emits `registration_id`-bearing events (ADR-0037).
- **D-REG-10/D-REG-12 share machinery**: waitlist promotion and amendment
  both materialize additional grants later, each with its own settlement
  request.
- With Round 7, **no inventory decision blocking Phase 2 remains open**.
  Still deliberately deferred: guest registration (D-REG-08), anonymous
  subject identity (follows guest registration), per-event Pennant scoping,
  and everything Phase 3.

## Round 6 — the Phase 2 gate review (full-tier interview)

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-COM-13 | German VAT scope at release | **Standard + reduced rates, reverse charge for B2B exhibitors with VAT ID, §19 UStG as operator flag. OSS out of release scope.** | adr → ADR-0030 |
| D-COM-14 | Invoice documents | **GoBD-compliant immutable PDF + archival, issued as hybrid ZUGFeRD. XRechnung deferred.** | adr → ADR-0031 |
| D-COM-02 | Invitation tokens vs vouchers | **Registration owns invitation tokens (access), Commerce owns vouchers (price). Exhibitor visitor codes are invitation tokens granting a free type.** | spec (Registration, Commerce) |
| D-COM-09 | Unassigned group admissions | **Admission holds holder-less placeholders, issued on confirmation (blesses the Phase 1 implementation); names attach later via claim links.** | adr → ADR-0032 |
| D-COM-06 | Entrance offline trust | **Option C: signature verification + PII-free revocation/checked-in delta feed. Zero PII on devices by default; holder-name display is a separate opt-in feature with its own Compliance decision later.** | adr → ADR-0033 |
| D-ADM-03 | Re-entry policy | **Unlimited by default; the event carries the policy knob (once-only / once-per-day / unlimited). Checkpoints stay policy-free.** | spec (Admission, Event) |
| D-ADM-04 | Day-scoped admissions | **First-class at release: an event-day concept with per-day admission validity, not just a from/until pair.** (User override.) | spec (Admission, Event) |
| D-EVT-03 | Resource capacity model | **Per resource type: unit mode (row per unit, exclusion constraint direct) or quantity mode (capacity column, summed overlap check).** | adr → ADR-0034 |
| D-EVT-13 | Resource catalogue scope | **Per event only — no venue-level catalogue at release.** (User override of recommendation.) | spec (Resources) |
| D-REG-04 | Waiting lists | **Registration-owned waitlist ships at release: quota exhaustion produces a waitlist entry. Resources has no queue and points at Registration's.** (User override.) | spec (Registration, Resources) |
| D-STF-01 | Staffing entry flow | **Self-service sign-up with per-team approval opt-in; an accepted assignment auto-creates the crew Admission via event contract (Staffing emits, Admission listens).** | spec (Staffing, Admission); **amended by Round 26 (#661):** an accepted assignment makes the person crew of the event, and the one crew ticket follows that (`CrewMemberAdded`), with no window (D-CRW-01, D-CRW-02) |
| D-CMP-11 | Result authority | **Handler results record directly and advance the bracket; the desk holds a correction capability.** | spec (Competition) |
| D-CMP-12 | Result corrections | **Distinct `MatchResultCorrected` event; `MatchFinished` fires once per play-through (amended 2026-10-05, #421): once per match, plus once more when a void re-announced the match and it is played again.** | spec (Competition, GameOps) |
| D-CMP-13 | Solo entrants | **A team of size one; the roster UI hides itself for size-1 teams.** | spec (Competition) |
| D-CMP-05 | Competition entry gate | **Confirmed Registration suffices to enter; admission possession is verified at check-in / match start.** (amended 2026-09-23, #330: a non-revoked admission held in one's own name also opens the gate, read from Competition's door-presence projection; losing either later removes nobody from a roster. See the competition design, §5.1 addendum.) | spec (Competition) |
| D-GOP-01 | Pool reuse | **Configurable per server pool** (user decision); fresh-per-match is the default mode, reuse mode requires a MatchHandler reset hook. | adr → ADR-0012 (updated) |
| D-GOP-02 | Provisioning fallback | **Bounded retries with backoff, then hand to the tournament desk via event. No static-pool rescue tier.** | adr → ADR-0012 (updated) |
| D-GOP-03 | Session liveness | **Provider status + handler heartbeats; loss past threshold emits `SessionUnhealthy` for the desk; never automatic mid-match teardown.** | adr → ADR-0012 (updated) |
| D-GOP-04 | Game catalogue | **GameOps owns games/modes/server requirements; Competition's Discipline references games by ULID and keeps a read model from GameOps events — carrying the fields ADR-0024 documented Competition actually consumes (avg match/stage minutes, signup rules, team size), not just name/icon.** | adr → ADR-0012 (updated), spec |
| D-CNT-05 | Media library | **Platform-owned, brand-scoped media library; modules reference media by ULID.** | adr → ADR-0035 |
| D-CNT-06 | Content localization | **Single locale per brand at release; a translation layer is a post-release platform decision.** | spec (Content) |
| D-CNT-07 | Audience restriction | **Entries are public or login-required at release; participant-gating deferred (would couple Content to Registration state).** | spec (Content) |
| D-MSG-02 | Web push | **Ships at release** (user override): a push MessageChannel driver joins mail + in-app. | spec (Messaging) |
| D-MSG-03 | Digests/batching | **Messaging owns digest windows and quiet hours as infrastructure** (user override); modules send per-change, Messaging coalesces. | spec (Messaging) |
| D-EVT-14 | Event editions | **`predecessor_event_id` ULID reference from the start** (user override of naming-convention default). | spec (Event) |
| D-EVT-15 | Event cardinality | **One brand per event; MULTI-venue at release** (user override): an event carries a venue list with a primary. | spec (Event) |
| D-BATCH | Accepted defaults | **Multi-currency fixed per brand · instalments not at release · bank reconciliation manual · amendment/transfer decided during the paid-flow build · deletion default anonymize with tombstone rows · Compliance scheduler watches DSR deadlines via Messaging · subject requests span the operator · audit = wildcard subscription + explicit recorder for eventless actions · role-assignment screen owned by Platform (users referenced by ULID) · per-event Pennant scoping deferred.** | spec (various) |

### Consequences already known

- **D-ADM-04, D-EVT-15, D-MSG-02, D-MSG-03, D-REG-04** all ADD release scope
  (day concept, multi-venue, push driver, digest infrastructure, waitlists) —
  the definition of done grows by five features relative to the recommended
  minimums, chosen deliberately.
- **D-COM-06 closes** — the last decision the log carried as explicitly open.

### ID corrections

Several IDs assigned during the interview collided with different topics
already numbered in `docs/inventory/*.md` (or, for D-CMP-01, with Round 1's
own use of that ID for the LanBrackets absorption decision). Renumbered to
keep one ID per topic:

| Interview ID | Topic | Corrected to | Reason |
|---|---|---|---|
| D-COM-02 | German VAT scope at release | **D-COM-13** | Collided with inventory's D-COM-02 ("Are invitation codes vouchers, or a separate concept?") |
| D-COM-03 | Invoice documents | **D-COM-14** | Collided with inventory's D-COM-03 ("What is a quota attached to?") |
| D-REG-02 | Invitation tokens vs vouchers | **D-COM-02** | This *is* inventory's D-COM-02; no D-REG series exists in the inventory |
| D-REG-05 | Unassigned group admissions | **D-COM-09** | This *is* inventory's D-COM-09 ("Who holds an admission that has no person yet?") |
| D-EVT-04 | Resource catalogue scope | **D-EVT-13** | Collided with inventory's D-EVT-04 ("Is Venue an Event sub-concept or its own entity?") |
| D-EVT-05 | Event editions | **D-EVT-14** | Collided with inventory's D-EVT-05 ("Where does 'event capacity' live?") |
| D-EVT-06 | Event cardinality | **D-EVT-15** | Collided with inventory's D-EVT-06 ("Who picks the concrete resource, and when?") |
| D-CMP-01 | Result authority | **D-CMP-11** | Collided with inventory's (and this log's own Round 1) D-CMP-01 — LanBrackets absorption, ADR-0019 |
| D-CMP-02 | Result corrections | **D-CMP-12** | Collided with inventory's D-CMP-02 ("Does Competition own a local `Match` row, or does match state stay remote?") |
| D-CMP-04 | Solo entrants | **D-CMP-13** | Collided with inventory's D-CMP-04 ("Is the game catalogue GameOps-only, or shared?") |
| D-CNT-02 | Media library | **D-CNT-05** | Collided with inventory's D-CNT-02 ("Do comments live in Content or in Community?") |
| D-CNT-03 | Content localization | **D-CNT-06** | Collided with inventory's D-CNT-03 ("Are announcements content, or are they messages?") |
| D-CNT-04 | Audience restriction | **D-CNT-07** | Collided with inventory's D-CNT-04 ("Where does 'I have seen this announcement' live?") |

Not renumbered: D-REG-04 (waiting lists), D-ADM-03, D-ADM-04, D-STF-01,
D-GOP-01 through D-GOP-04, D-MSG-02, D-MSG-03 — none of these strings are
used anywhere in `docs/inventory/*.md`, so there is no collision, even though
some (D-STF-01, D-GOP-*) cover ground the inventory raised under a different
module's ID. D-COM-06, D-CMP-03, D-CMP-05, D-EVT-03 already matched the
inventory's numbering for the same topic and needed no change.

## Round 5 — Phase 1 finish and kernel start

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-COM-12 | Zero-value orders | **`settlement: free` creates no Commerce record at all.** Commerce participates only when money moves; free-registration reporting is Registration's. | adr → ADR-0026 |
| D-REG-08 | Guest registration in Phase 1 | **Registrants must hold an account.** Guest registration is deferred; it requires a non-account subject identity (Compliance) and its own ADR when it comes. | spec (Registration, Identity) |
| D-EVT-12 | Event time storage | **Wall-clock local time plus IANA timezone as data.** UTC would silently shift promised local times when offset rules change. System timestamps stay UTC. | adr → ADR-0027 |
| D-MSG-01 | Mail transport topology | **Per-brand transports from day one**, credentials as encrypted brand data, fallback to the operator/default mailer when unconfigured. DMARC alignment per brand domain by construction. | adr → ADR-0028 |

### Consequences already known

- **D-REG-08** keeps the Identity SPEC's guest-subject question open but
  removes it from the Phase 1 critical path. The account-scope question next to
  it was already settled by ADR-0016 — the SPEC is updated to say so.
- **D-MSG-01** moves credential encryption, per-brand suppression and
  per-brand bounce webhooks into Messaging's release scope.

## Round 4 — naming and the one-application rule

| ID | Decision | Chosen | Status |
|---|---|---|---|
| N-1 | Predecessor naming | **"Konventix" for everything forward-looking; "LanCore" survives only as the proper name of the historical codebase** at `/home/mkohn/git/lan-software/LanCore`. Never use it for the system being built. | spec |
| N-2 | Separate applications | **There are none.** LanBrackets → Competition (ADR-0019), LanShout → Community (ADR-0021), LanHelp → retired, replaced by the Support module (ADR-0022). No future feature gets its own deployment. | spec |
| N-3 | Offline entrance client | **ADR-0002's carve-out stands, and gets built properly.** A genuinely offline-capable client — signed tokens, local validation, reconciliation on reconnect — because a door that stops when the uplink drops ruins an event. | decided |

### Consequences already known

- **N-1** cost the least of the three options but leaves the retired name in the
  documentation. Accepted deliberately: it is the accurate name of a real
  codebase, and the alternative made ~450 comparison rows read as false claims
  about the current system.
- **N-3 conflicts with ADR-0018.** Door payment is a Commerce POS operation and
  needs connectivity; offline admission validation does not. Both are true, so
  the offline client validates and admits but cannot take money. This constrained
  **D-COM-06**, since closed in Round 6 (ADR-0033: the offline client validates
  and admits but cannot take money).
- **N-3 is new work, not a port.** The predecessor's entrance client was never
  offline: it did a local signature pre-check and then always called the
  authoritative endpoint, so the door stopped when the uplink did.
- Module count is now **19**; `module-map.md` carries Support and an explicit
  "the satellites are gone" section.

## Round 8 — Competition surface design (2026-09-18, GitLab #32/#33)

Taken against the module as shipped in slice 10 and SXLAN's measured
tournament history in the Eventula dump. Full text:
`docs/superpowers/specs/2026-09-18-competition-design.md`.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-CMP-15 | Competition lifecycle | **Explicit `CompetitionStatus` with enforced transitions; `SignupClosed` between `Published` and `Running`** so signups close before anything starts. (User requirement.) | spec (Competition) |
| D-CMP-16 | Non-bracket contests and stages | **A `leaderboard` stage format (scored entries, optional heats, organizer verification). Multi-stage modelled now — `entry_source`, `advance_count`, a `SeedSource` seam — one stage in the UI.** | spec (Competition) |
| D-CMP-17 | Team formation | **Invite code per team, captain as a member role, a public "interested to play" list, incomplete teams held and resolved by the organizer at signup close (fill from the list or decline). No join requests, e-mail invites or substitutes.** (User spec.) | spec (Competition) |
| D-CMP-18 | Check-in | **Per competition: none / self-service window / desk, plus an optional requirement that the roster was checked in at the event door** via a presence read model from Admission's events. (User decision.) | spec (Competition) |
| D-CMP-19 | Results | **Participants report; agreeing reports record and are then orga-only; differing reports dispute, resolved with a mandatory note; score entries carry optional/required proofs and need verification; corrections cascade and void downstream results; every step is a match-history row.** (User spec.) | spec (Competition) |
| D-CMP-20 | Seeding | **Random by default, drag-order override, regeneration until the first result.** | spec (Competition) |
| D-CMP-21 | Scheduling depth | **`starts_at` plus desk-set `scheduled_at` per match and per round; board and estimator stay #117.** | spec (Competition) |
| D-CMP-22 | Bracket rendering | **Port LanBrackets' canvas onto semantic tokens, table view as the accessible alternative; public pages poll.** (User: porting is okay.) | spec (Competition) |
| D-CMP-23 | Capabilities | **`ManageSchedule`, `CheckInEntrants`, `ViewEntrantContacts` added; Tournament Admin and Tournament Desk as default roles.** Closes #135 for this module. | spec (Competition) |
| D-CMP-24 | Swiss pairing | **Swiss stays available with greedy pairing; blossom deferred until a Swiss competition is planned.** | spec (Competition), #33 |
| D-CMP-25 | Eventula tournaments | **Not imported** — results lived in Challonge, the dump holds none. | — |
| D-GOP-04 (amended) | Catalogue read model | **`Discipline` is the source of record for contest defaults; GameOps' catalogue event carries identity and operational fields only.** | adr → ADR-0062 |
| D-SUP-01 | Feedback scope | **Ship #88 completely — launcher, report, console, reporter access, mails — ordered in four slices; no cutover-week subset.** (User decision 2026-09-21.) | spec (Support design 2026-09-21) |
| D-SUP-02 | Where the launcher lives | **On every brand host and on the operator console; Support becomes non-gateable** because `ModuleGate` reads "no brand" as inactive. (User decision.) | adr → ADR-0063 |
| D-SUP-04 | Context trust boundary | **Server-derived fields overwrite client fields; two correlation ids (page and submission); a five-visit ring buffer supplies the previous page with its own id.** | spec (Support design §5) |
| D-SUP-05 | Guests and abuse | **Guests file with an address; per user/IP and per-address throttles, honeypot answering a fake 201, no stored IP; `CaptchaVerifier` seam with no driver.** (User: keep a captcha in mind.) | spec (Support design §6.4) |
| D-SUP-06 | "Kauf betroffen" alarm | **A metric plus a vmalert rule on the alert channel (#96), and an operator notice on Support's own topic — never Commerce's `commerce.operations` key.** | spec (Support design §7, §10.6) |
| D-SUP-07 | Reporter access | **"My support requests" for accounts; guests get the whole process by mail with 30-day signed links and a self-service re-issue that mails the stored address.** (User decision.) | spec (Support design §8) |
| D-SUP-08 | Privacy and retention | **No screenshots, form contents or IP; 180 days after closing; GDPR export by user id and by address, erasure keeps the row.** | spec (Support design §11) |
| D-SUP-10 | Operator notification | **Every new request notifies triage holders in-app and by mail; the monitoring alert is out of band and additional.** (User decision.) | spec (Support design §7) |
| D-REG-13 | Attendee list on the event page | **Opt-in per person (`users.listed_in_attendees`, default off) and switched per event by the operator (`off`/`members`/`public`, default off); the count may show under the event switch alone, names need both; confirmed registrations only, one entry per person, username only — never display name, e-mail, billing fields or the user ULID; profile link only where Community is active.** (Bugfix round 2026-09-21, Task 15.) | adr → ADR-0064 |
| D-IDP-14 | Names on participant surfaces | **The handle (`@username`) on every public and logged-in page, linked to `/u/{username}` when Community is active for the brand; the real name only in the console and on documents.** Person read models store `username` beside `display_name`. (User decision 2026-09-21.) | adr → ADR-0065 |

## Round 9 — after release 0.7.0 (2026-09-21, operator interview)

Taken on the dev instance after the 2026-09-21 round (plan
`docs/superpowers/plans/2026-09-21-bugfix-round.md`) had rolled out as 0.7.0.
Each item names a follow-up the round left open; the chosen option is the next
round's work.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-COM-20 | Prices on public pages outside the shop | **Gross end prices everywhere** — a Commerce enrichment for the event landing page, the `tickets-for-event` block and every other public price, as the shop and cart already have (#234). | next round |
| D-REG-14 | Attendee list defaults | **Both defaults stay off** (per-person opt-in and per-event switch); "members" stays "signed in on the brand host". Confirms D-REG-13. | adr → ADR-0064 |
| D-IDP-15 | Real names in the remaining spots | **Handle everywhere, mails included**: the Community profile wall drops the display name beside the handle; the claim-link mail names the inviter by handle. Real names stay on invoices and tickets only. | next round |
| D-IDP-16 | Passkey scope | **Per site**: the relying party is the request host, a passkey works on the brand host or console it was created on; cross-brand passkeys are not planned. | shipped 0.7.0 |
| D-REG-15 | Changing a registration's quantity | **Partial cancellation with a per-unit refund**, releasing quota and admissions accordingly; the waitlist keeps one unit per person. | next round |
| D-MSG-10 | Mail quota accounting | **Budget per transport**: a brand with its own SMTP transport has its own hourly and daily budget; brands on the default mailer share one, whose daily window rolls over at UTC midnight. | shipped 0.7.0 (UTC day: next round) |
| D-IDP-17 | Sessions list on redis | **Redis with a per-user session index**: a custom session handler keeps a set of session ids per account on login, activity and logout so the list and per-session revoke work on redis as on the database driver. Location stays the IP address. | next round |
| D-IDP-18 | Recovery codes shown once | **Enforced server-side**: Fortify's GET route for the codes is replaced by an Identity-owned path that serves a set only once, right after confirmation or regeneration. | next round |
| D-MSG-11 | Digested announcements | **Each digest item carries its link** to the news entry. | next round |
| D-PLT-12 | Media variants and venues | **`media:regenerate-variants` backfills missing variants after deploy; the venue edit page gets an opening-times editor.** xpertise stays unset on dev. | next round |
| D-REG-16 | Entry conditions, policy bindings, re-consent | **Designed now and built directly on develop, no issues**: one spec plus ADR for entry conditions on registration types and policies bound to an event, a type, a payment provider or an entry condition, and re-consent to contract policies on login or before critical actions. | next round |

## Round 10 — entry conditions, policy bindings, re-consent (2026-09-21, operator interview)

D-REG-16 of Round 9 sent this one to design first. The spec
(`docs/superpowers/specs/2026-09-21-entry-conditions-and-policy-bindings-design.md`)
put twenty-five decision points to the operator, who answered all of them in one
sitting on 2026-09-21. Four answers went against the spec's recommendation
(D-REG-19, D-CPL-03, D-CPL-07 and D-CPL-08 — marked below); the spec now states
every answer as a fact and keeps the rejected recommendation's reason beside it.
ADR-0066 is accepted. The build is Tasks 30–33 of
`docs/superpowers/plans/2026-09-21-round-4.md`, in the spec's §16 order.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-REG-17 | Scope of an entry condition | **Brand-wide and reusable**, with an optional `event_id` pinning a one-off condition to a single event. A shared ULID is what a policy binding points at. | Task 30 |
| D-REG-18 | How a type declares its conditions | **A pivot table**: several reusable conditions per type, with a `position` for the order they render in. | Task 30 |
| D-REG-19 | Editing conditions on a live type | **Freely editable after the type has sold** — *against the recommendation to freeze them with ADR-0060's other axes*. The evidence is the assertion snapshot, not the pivot: existing registrations keep their snapshots, a condition added later is "not asserted" for them and the console shows that state, removing a condition keeps the historic assertions, and the type editor warns before saving. | Task 31 |
| D-REG-20 | Assertions when `quantity > 1` | **One assertion per registration** — the registrant asserts for the contractual act; per-holder declarations through claim links are a follow-up. | Task 31 |
| D-REG-21 | Someone will not tick the box | **Refused on submit, plus the alternative-type link**: a nullable `alternative_registration_type_id` drives a "buy the regular ticket instead" link beside the error. | Task 31 |
| D-REG-22 | Verification kinds | **The three kinds** (`self_declared`, `document_at_door`, `operator_checked`); `operator_checked` is **advisory** and fills a worklist. A blocking check is `approval: required` on the type — one mechanism, not two. | Task 31 |
| D-REG-23 | Retention of an assertion | **The registration's own clock**, started by `EventConcluded` and published as a Compliance rule. Never the ten-year bookkeeping floor. | Task 31 |
| D-REG-24 | Registration capabilities | **`ManageEntryConditions` and `VerifyEntryConditions`** — defining a fare condition and judging a document at the door are different jobs. | Task 30 |
| D-ADM-06 | Depth of the door integration | **The label rides on the admission, the scan shows it, the door records `confirmed`/`refused` onto the assertion**, queued offline like every other scan write. A refusal never revokes an admission. | Task 33 |
| D-ADM-07 | Documents and visibility of the label | **Never a document.** Visible to the door and the operator console; the **document hint prints on the ticket PDF**; **nothing on the badge** — the holder needs to know what to bring, the room does not need to know what they paid. | Task 33 |
| D-CPL-02 | Binding target model | **One `kind` plus one `target_key` string** — ULIDs for entities, the provider key for a provider; a fifth kind must not cost a migration. | Task 30 |
| D-CPL-03 | Combining several bindings | **OR within a kind, AND across kinds** — *against the recommendation of a flat OR*. The resolver's rule and the console's wording say so ("applies when any of the events match **and** any of the types match **and** …"), and "Stripe addendum only at event X" is now expressible directly. | Task 30 |
| D-CPL-04 | A policy with no bindings | **Applies everywhere this brand sells** — today's behaviour, unchanged; the console says so out loud, because the empty state is the meaningful one. | Task 30 |
| D-CPL-05 | Binding an operator-wide policy | **Allowed**; the binding carries a `brand_id` where a brand binds the operator's text to its own event, null where the operator binds globally. | Task 30 |
| D-CPL-06 | How the checkout learns types and conditions | **A `binding_context` bag on `RegistrationSettlementRequested`**, persisted on the order line as opaque JSON Commerce never interprets. **No backfill** — existing orders resolve unbound policies only. | Task 32 |
| D-CPL-07 | Provider versus the consent control | **Two-step checkout** — *against the recommendation of a partial reload*: choose the provider, then a confirmation step listing the texts with the accept control. A single-provider brand goes straight to the confirmation step; going back clears the acceptance. | Task 32 |
| D-CPL-08 | The role of a bound text at checkout | **`requires_consent` alone decides** — *against the recommendation of a `checkout_role` column*: any matching bound policy is shown, the version's `requires_consent` decides checkbox versus information, no new role column, ordering `terms`/`withdrawal` first and then the rest by name. | Task 30 |
| D-CPL-09 | What a consent record carries | **`policy_binding_id` plus a `binding_context` snapshot** — "why was this person asked, and for which purchase" becomes one row. | Task 30 |
| D-CPL-10 | Which event carries a declaration | **The per-module events, extended**: `CheckoutConsentGiven` (Commerce) and a new `RegistrationConsentGiven`, both with a binding context. | Task 32 |
| D-CPL-11 | Labelling binding targets in the console | **A Platform `TargetDirectory`** registry each module contributes options and labels to, in `SlotRegistry`'s shape; an unknown target is renderable, not a crash. | Task 32 |
| D-CPL-12 | What marks a text as a contract | **`lawful_basis = contract`, reused** — no second flag that can disagree with the first. | Task 33 |
| D-CPL-13 | Which acts are critical | **Contract-creating acts only**: registration submit, checkout start, cart checkout, amendment, waitlist conversion, ticket-claim acceptance. An outstanding text never costs someone their account, tickets or order history. | Task 33 |
| D-CPL-14 | Where the re-consent gate lives | **A `require-contract-consent` alias**, registered by Compliance and applied by the owning module to its own critical routes, mirroring `require-consent`. | Task 33 |
| D-CPL-15 | The interstitial | **`policies.required`, reused** for login and mid-session, with one line naming the act. No modal — a legal text behind a dismissible overlay is not an agreement. | Task 33 |
| D-CPL-16 | The binding capability | **Compliance's own `ManagePolicyBindings`**, separate from `ManagePolicies`: binding a text to a product changes who is bound by it without changing a word of it. | Task 30 |
| D-CPL-17 | Measuring a refusal | **Derived** from prompts against grants, plus a **"Not now"** button on the interstitial **without its own counter** — a consent screen with only one way out is not a choice. | Task 33 |
| D-SUP-11 | Support retention window | **`config/support.php` `retention.days = 180`**; Compliance's retention-rules UI stays unwired. (Interview 2026-09-21.) | plan Task 34 |
| D-SUP-12 | Console-filed request notices | **Only accounts holding `platform.access-admin`** are notified for a request filed on the operator console (no brand). | plan Task 35 |
| D-SUP-13 | Sidebar badge | **`NavigationRegistry` gains an optional per-item count resolved per request; Support shows its open requests there.** | plan Task 36 |
| D-SUP-14 | Slices | **All four slices built now on `develop`, each commit closes its issue (#304–#307), milestone Phase 4 - Hypercare.** | plan Tasks 34–37 |

## Round 11 — release 0.34.0 (2026-10-21, operator interview)

Six triage briefs (B1 date format, F1 competition pre-signup, F2 ticket-stats
and seat-plan blocks, F3 seat-plan point of view, F4 version block, F5 shop
fulfillment) were checked against the code and put to the operator in one
sitting on 2026-10-21. Everything ships in milestone **0.34.0** (freeze
2026-11-06, SX31 on 2026-11-20). The operator waived a separate spec review:
SPEC.md, ADR and TODO.md changes travel with the implementation merge
requests. Two briefs rested on premises the code does not hold, recorded here
so nobody re-plans them: competitions already accept signups before the event
and already judge eligibility by ticket rather than door check-in (F1), and
stations exist nowhere in the code (F3, F5). "Warteliste" in the F1 brief is
withdrawn by the operator: pre-signup exists so tournament organisers see the
demand early, not to queue for full tournaments.

ADR numbers reserved for this round: **ADR-0085** ticket lock and ticket
holding (D-ADM-08, D-PLT-23), **ADR-0086** stations as plan elements
(D-RES-01), **ADR-0087** pickup fulfillment between Commerce and Admission
(D-COM-22), **ADR-0088** operator date format "automatic" (D-PLT-19),
**ADR-0089** public names on the seat plan (D-RES-08).

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-PLT-13 | Advanced SAST on main | **Manual for the 0.34.0 cycle**, switched by `SAST_ON_MAIN`; dependency scanning and secret detection unchanged. | #565 |
| D-PLT-14 | Pest suite on merge requests | **Only the directories the diff maps to** (`contrib/ci-test-selection.sh` over `verify-plan.sh`) plus `tests/Unit`; the full suite whenever the plan says so, a path is unmapped, the target is main or the diff cannot be computed. A cross-module break is first seen on develop — accepted. | #565 |
| D-PLT-15 | Block infrastructure before new blocks | **One preparatory slice**: a `ViewerIndependent` marker interface replaces the central allow-list (ADR-0003), an editor-context hook lets a block type hand its editor options, and `BrandCache::remember` gets a fill lock / stale-while-revalidate against the herd at 10k users. | 0.34.0 |
| D-PLT-16 | Who sees the instance version | **Public: Major.Minor only** ("0.34"), identical for every viewer and therefore cacheable; the exact version, commit and build date only in the console. Cache keys keep using the full version. | 0.34.0 |
| D-PLT-17 | Source of the version | **The Helm chart stays the source of the SemVer**; CI adds `APP_COMMIT` and the build date (`app.commit`, `app.build_date`). No VERSION file. | 0.34.0 |
| D-PLT-18 | Footer version line | **The hard-coded line in `AppFooter.vue` goes**; the version appears through an `instance-version` block in a footer column, and the default column is migrated to carry it so nothing disappears. The console gets its own version display. No `/version` endpoint, no meta tag. | 0.34.0 |
| D-PLT-19 | Date language versus the operator format (#242) | **Worded dates always follow the user's language.** The operator date format gains **"Automatic (follows language)"**, which makes numeric dates follow the language too; existing operators keep their pattern, new operators start on automatic. | 0.34.0, ADR-0088 |
| D-PLT-20 | Time-zone hint on event times | **Only when the viewer's zone differs from the event's**, as a short abbreviation through `Intl` (CET/MEZ). Event times stay the organiser's wall clock (ADR-0027). | 0.34.0 |
| D-PLT-21 | Default event range | **`dateStyle: 'medium'` with `Intl.DateTimeFormat#formatRange`**, collapsing shared parts. | 0.34.0 |
| D-PLT-22 | Server-rendered dates | **Event dates in mails and the ticket PDF are worded in the recipient's language** (`translatedFormat` under `Locales::within`); invoices and credit notes stay numeric. No reply on the reporter's feedback thread, changelog only. | 0.34.0 |
| D-PLT-23 | "Holds a valid ticket for this event" | **A Platform contract `TicketHolding`** in `EventAudience`'s shape, bound by Admission, failing closed when unbound. Shared by Competition (D-CMP-40) and Commerce (D-COM-21). | ADR-0085 |
| D-ADM-08 | Ticket lock | **Admission owns `admission_locks`** (admission, origin module, reason, reference id), set and released by events from the owning module. A lock refuses holder changes (assign, unassign, claim, claim links) and names what holds it; cancellation, refund and revocation are not refused — they release the lock and the owning module reacts. | ADR-0085 |
| D-RES-01 | Where stations live | **A new plan element kind `station`** in Resources: name, type (check-in, infopoint, tournament desk, coffee bar, pickup), position, heading, active; projected on publish like places. One model for the point of view (F3) and pickup points (F5); it needs a published plan. | ADR-0086 |
| D-RES-02 | Point-of-view transform | **90° steps only, no mirror**, a pure view transform about the view centre; labels stay horizontal. The editor stays in plan orientation. | 0.34.0 |
| D-RES-03 | Viewpoints | **Every station is a viewpoint** (looking along its heading) **plus named presets per plan**, created ad hoc in the organiser view. The last view is remembered per device. | 0.34.0 |
| D-RES-04 | Where the rotated view appears | **A new read-only organiser plan view** (live occupancy, full screen, the view in the URL, for `view-resources` not only `manage-plans`), **seat assignment** (tap opens the claim dialog), **the admission check-in desk** (guest's seat highlighted) and **the competition check-in desk** (members' seats). | 0.34.0 |
| D-RES-05 | Information on seats in the organiser view | **Name, team and competition status.** Team and status need read models fed by Competition events. | 0.34.0 |
| D-RES-06 | Printing a view | **Browser print** with a print stylesheet; no server-side PDF/PNG. | 0.34.0 |
| D-RES-07 | Public seat-plan block | **One plan per block** (several floors, several blocks), read-only, occupancy and category colours, an accessible list view, data from a cached lazy endpoint. **Includes** the signed-in holder's own seat (client fetch, the block stays cacheable), stations and annotations. Resources registers the block; its SPEC's "does not own" line is corrected. | 0.34.0 |
| D-RES-08 | Names on the public seat plan | **Opt-in, default off**, amending ADR-0064 in its shape. Ships in **0.34.1** with the entrance pickup handover (F5e): 0.34.0 was released without both (operator, 2026-10-22). | ADR-0089 |
| D-REG-25 | Ticket-stats block figures | **Exact numbers by default** (sold, total, bar); the operator can reduce a block to status only. "Sold" is active registrations (cart holds included), never `quota.consumed`. | 0.34.0 |
| D-REG-26 | Event-wide ticket total | **An event sum**: sold = active registrations of the selected types, each once; total = the capacities of the distinct quotas of those types, where a quota covering every selected type replaces the others. | 0.34.0 |
| D-CMP-37 | What pre-signup is | **A binding entry** through the existing signup window — team and roster, ticket requirement, ticket lock. Demand shows in the entry counts; the interest list stays beside it. | 0.34.0 |
| D-CMP-38 | A full competition | **Refused, as today. No waiting list**, no promotion. | 0.34.0 |
| D-CMP-39 | A member loses their ticket (amends D-CMP-05) | **The member leaves**: a solo entry is withdrawn (`ticket_lost`, with a mail), in a team only the member is removed and the team becomes incomplete and keeps its slot; the organiser's fill/decline at close applies. *D-CMP-05's "losing either later removes nobody" no longer holds.* | 0.34.0 |
| D-CMP-40 | What a valid ticket is | **A non-revoked admission in the user's own name**; crew admissions count. The registration leg of eligibility goes, and that admission is the one locked. | 0.34.0 |
| D-CMP-41 | Approval | **None**: passing the ticket check registers the entry (a team stays incomplete until its roster is full). | 0.34.0 |
| D-CMP-42 | A `signup_mode` field | **No.** The window says it; the console suggests the event start as the signup close; after close only the organiser adds. | 0.34.0 |
| D-CMP-43 | Mails | **Entry confirmed, withdrawn by the system (transactional), reminder before signup close (24 h, captains of incomplete teams and interested users without an entry), team complete** (the existing `competition.roster-filled`), all on `competition.entries`. | 0.34.0 |
| D-CMP-44 | Feature flag | **None beyond the module gate**; opt-in per competition through its window. | 0.34.0 |
| D-CMP-45 | Seeing the demand | **A console overview per event** (entries complete and incomplete, players, interested, limit, signup close) **and a CSV export per competition**. | 0.34.0 |
| D-CMP-46 | Blocks | **Competition list with call to action, single competition, participant list, signup-close countdown.** | 0.34.0 |
| D-CMP-47 | Joining a team | **A QR code of the join link on the captain's team page.** | 0.34.0 |
| D-CMP-48 | One person in two teams of a competition | **Refused**: one live entry per person per competition (a gap the code had). | 0.34.0 |
| D-COM-21 | Fulfillment per order | **Exactly one fulfillment type per order, `none` included**: drinks are their own order, and `pickup_at_event` needs a ticket the buyer already holds (D-PLT-23). | 0.34.0 |
| D-COM-22 | Store and Admission at the handover | **Commerce owns the pickup code and the line status**; the console is Commerce's. The entrance PWA later calls a Platform contract `PickupHandover` that Commerce binds. | ADR-0087 |
| D-COM-23 | Who may collect | **Whoever shows the code**; the console shows the ticket holder's name and check-in state as a hint, never a block. The age check is on the person collecting. | 0.34.0 |
| D-COM-24 | Line status | **paid → prepared → handed over**, partial handover allowed. | 0.34.0 |
| D-COM-25 | Pickup points | **One active pickup point per event** (a station of type pickup); the model allows more later. | 0.34.0 |
| D-COM-26 | Deposit | **An optional deposit amount on product or variant**, added as its own invoice line at the goods' tax rate. Returns are out of scope. | 0.34.0 |
| D-COM-27 | Sizes and crates | **Variants**, each with price and stock. | 0.34.0 |
| D-COM-28 | Other fulfillment types | **`pickup` at the operator's address works; `shipping` is an enum case only.** | 0.34.0 |
| D-COM-29 | Cancelling a pre-order | **No self-cancellation**; refunds only by the organiser (existing partial refund). Goods not collected are forfeited after the event, said in the shop and the confirmation. | 0.34.0 |
| D-COM-30 | Quantity limit | **Variant stock only**, no per-person limit. | 0.34.0 |
| D-COM-31 | Who hands over | **The existing order-management permission**; every handover audited (user, time). | 0.34.0 |
| D-COM-32 | Reminder | **The day before the event**, morning in the event's zone, open pickups only. | 0.34.0 |
| D-COM-33 | Catalogue | **Categories as their own brand-scoped entity**, one per product; tax stays per product; `age_restriction` none/16/18 with a shop hint and a confirmation at handover; the pre-order deadline per product with a category default; online-only handover; no on-site sales in the console. | 0.34.0 |
| D-PLT-24 | What may slip to 0.34.x | **The PWA handover (F5) and names on the public seat plan (F2)**; nothing else. | 0.34.0 |
| D-CMP-49 | A ticket nobody is named on at signup (follow-up to D-CMP-40) | **A booking's tickets keep no holder until somebody is named.** The signup page and the join form detect a ticket of the event the person bought and nobody is named on, while they hold none, and offer one click **"Dieses Ticket mir zuweisen"** on Admission's existing "this one is mine" (`AssignHolder`, `admission.holder.store`); the signup then continues. No automatic assignment, no new Admission write path, no change to the ticket's data model; Competition learns of the bought ticket from its own read model of Admission's events. | 0.34.0, #590 |
| D-CMP-50 | Real names on the public competition pages | **Fixed in 0.34.0, not later:** the competition page, the team page and *Meine Turniere* print the handle (`@username`, a profile link where Community is on) instead of the display name, and the real name is not in the props at all (ADR-0065); the two refusals that name teammates follow. Found while building the F1c participant block. The console keeps real names. | #598 |
| D-COM-34 | How the deposit is entered (amends D-COM-26) | **Gross**, on product and variant (the variant overrides): the amount the buyer pays, so a fixed deposit (0,25 EUR single-use, § 31 VerpackG) is hit at any quantity — a two-decimal net amount cannot (0,21 × 100 = 24,99 EUR). Net and tax are derived per order line from quantity × gross: net = round(gross ÷ (1 + rate), 2), tax = the rest. The columns become `deposit_gross`; existing net values are migrated as net × (1 + rate), rounded to cents. The editor says "Pfand (brutto)". | 0.34.0, #597 |
| D-COM-35 | Bank transfer for `pickup_at_event` orders | **Due at the latest on the day before the event starts** (event zone). An order placed too late for that is not offered bank transfer — instant methods only. Unpaid orders lapse through the existing unpaid-order cancellation before the event. | 0.34.0, #597 |
| D-CMM-09 | Real names in the Community chat and presence list | **Fixed in 0.34.0, not later (operator, 2026-10-22):** the chat panel on the competition and match pages, the event room, the hub card and the "who is here" list print the handle (`@username`) instead of the display name, and the real name is not in the Inertia props, the JSON answers or the Reverb payloads at all (ADR-0065). Same approach as D-CMP-50; the desk inbox and the moderation page of the console keep real names. | #600 |

## Round 12 — row tickets (2026-10-22, operator discussion)

One feature, put to the operator in one sitting on 2026-10-22 after the code
was checked the same day: a **row ticket** that a clan or team buys once, which
admits a fixed number of people and books one whole row of the hall plan.
Everything ships in milestone **0.35.0**; the design is
`docs/superpowers/specs/2026-10-22-row-tickets-design.md`, the SPEC, ADR and
TODO changes travel with slice 1's code (#610), as in Round 11. Three
premises of the discussion do not hold in the code and are recorded so nobody
re-plans them: grid rows are no entities (a layout `group` only groups places
and its label is not projected), today's seat picking happens strictly after
confirmation with no hold at submit (ADR-0060 §5), and Community chat has **no
word filter** — `PostMessage` checks length only. The operator answered four
of the design's interpretations the same day, folded into the rows below:
bank transfer is allowed for row tickets (D-RES-10), the attendee count stays
ADR-0064's (D-REG-28), and the group name gets no word filter and shows on the
public plan only under the event's seat-names switch (D-RES-14). The other
interpretations stand in the design's §15 for the operator to confirm.

Two more 0.35.0 topics joined the round the same day: entrance checkpoints on
plan stations (D-ADM-09, design
`docs/superpowers/specs/2026-10-22-checkpoint-stations-design.md`) and payment
methods per ticket type (D-REG-32, D-COM-36 … D-COM-39, design
`docs/superpowers/specs/2026-10-22-payment-methods-design.md`); the whole
0.35.0 design ships with slice 1.

ADR numbers reserved for this round: **ADR-0090** row tickets book a whole row
(D-RES-10, amending ADR-0060) and **ADR-0091** payment methods per ticket type
(D-COM-36, amending ADR-0046, ADR-0071, ADR-0080 and ADR-0081).

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-REG-27 | What a row ticket is | **A ticket type that grants N admissions (e.g. 6) and claims one whole row**; the row may have more seats than people (6 people can block 10 seats), and the whole row is blocked. | 0.35.0, #611 |
| D-RES-09 | Where rows come from | **Rows are an entity of their own**, formed by hand in the plan editor from any selected seats ("Form row"), independent of the layout `group` (a seat may be in a group and in a row, and in at most one row). A row carries a **label** ("Reihe 3"), shown to the buyer, on tickets and at check-in. | 0.35.0, #610 |
| D-REG-28 | Seats, plan and quota | **Rows and single tickets share the same seats, plan and quota, and the quota counts seats**: a row ticket consumes its row's seat count (10) though it admits 6. Capacity views (sold-out logic, ticket-stats bar, seat occupancy) count seats; attendance views (check-in counts, demand overview, attendee count) count people (admissions); the console shows e.g. "1 row · 6 people · 10 seats". *Answered 2026-10-22:* the public attendee count stays as today (ADR-0064 §2 unchanged, registrants); only a row ticket's own figures differ — capacity in its row's seats, people in its admissions. | 0.35.0, #611 |
| D-REG-29 | Which rows fit | **The ticket type declares a row size range** (min/max seats); buyers are offered only rows that fit. | 0.35.0, #611, #612 |
| D-RES-10 | Collisions and the checkout | **Only completely empty rows can take a row ticket**; a seat booked by any other ticket, or a blocked seat, rules the row out. **Checkout holds a free fitting row** (clocked hold, ~30 min, reusing first-fit claim fulfilment), payment confirms it; no fitting empty row means the row ticket is sold out; the quota is booked with that row's exact seat count. Afterwards the buyer may **switch to another empty fitting row** (quota adjusted). *Answered 2026-10-22:* **bank transfer is allowed** — the deferred settlement confirms the row, it stays booked while the transfer is pending (quota counted from placement), and the existing cancellation of an overdue transfer releases every place and the quota. *Answered as well:* an unpaid transfer or door payment is **never cancelled automatically, always by hand** from the existing lists (ADR-0071 point 7; `CancelUncollectedOnSiteOrders` after the event for the door), and the organiser gets a list of pending row tickets linking there; **approval is allowed** on a type with the row grant (no type of its own) — the row is booked without a clock and counted in the quota, approval keeps it, rejection or withdrawal releases every place and the quota. | 0.35.0, #612, #614, ADR-0090 |
| D-RES-11 | Keeping singles out | **A per-row "groups only" switch** keeps singles out of a row; unmarked rows are open to everyone. | 0.35.0, #610 |
| D-RES-12 | Seats inside the row | **Holders must pick their seat inside the row themselves** and may move to any free seat of their row; swaps between holders stay organiser-only. Organisers can pick and change seats and **move the whole row**; on a move, picks **map by position**, and holders without a counterpart become unpicked and are told. | 0.35.0, #613 |
| D-RES-13 | Getting everyone seated | **Reminder mails 7 days and 1 day before the event** to holders without a seat and to a buyer whose tickets are not yet handed out, and **an organiser list of unpicked holders**. No auto-assign; check-in is not blocked. | 0.35.0, #614 |
| D-REG-30 | Cancelling part of a row ticket | **No partial refund or cancel of a row ticket's admissions** — "the row has the admissions in it". | 0.35.0, #611 |
| D-RES-14 | How a booked row looks | **Blocked, everywhere, the public plan included**; on hover "Blocked by row ticket" plus an optional **group name** the buyer sets (clan or team; plain text, about 40 characters, editable by the buyer until the event starts, organisers can edit or clear it, through the same word filter as Community chat — see the answer below). **Hovering a seat shows the group name together with the seat's occupant**: on the public plan the occupant's handle, and only if they opted in under F2c/ADR-0089 (otherwise just the group name); in the console the real name, as elsewhere in the console. *Answered 2026-10-22:* **no word filter** for 0.35.0 (the chat has none either; a shared filter for chat and group names is a later follow-up) — a length limit, and organisers can edit or clear any group name; on the public plan the group name **follows the event's seat-names switch** (F2c): off, a booked row reads only "Blocked by row ticket"; on, the group name plus the opted-in holders' handles per seat. The console always shows the group name and real names. | 0.35.0, #615 |
| D-REG-31 | Invoice for row tickets | **Allowed** (operator, 2026-10-22): a row ticket on an invoice type — or with an invoice chosen at checkout (ADR-0091) — keeps its row from placement like a deferred settlement, and it is released only when it is cancelled by hand. | 0.35.0, #611, #612, ADR-0090 |
| D-ADM-09 | Entrance checkpoint and plan station | **An Admission checkpoint may name a station of its event's published plan**, from Admission's own read model of `StationChanged` (keyed by the station id alone, idempotent); the checkpoint list and the entrance device show where on the plan they are. Whether a pickup station implies `hands_over_pickups` is the design's interpretation to confirm (it does not, ADR-0087 point 10). | 0.35.0, #620 |
| D-REG-32 | Payment methods per ticket type | **A ticket type enables a list of payment methods** from the brand's connectable accounts (`stripe`, `mollie`, `unzer`, `bank_transfer`, `on_site`; never `manual` or `none`) **plus `invoice`**; an empty list means all of the brand's (as today). Not a frozen axis: a change affects future checkouts only. | 0.35.0, #616, ADR-0091 |
| D-COM-36 | Invoice as a payment method | **Invoice becomes one option in that list**: choosing it requires a full billing address and issues the Rechnung with the type's terms, as invoice types do today; today's organiser-only invoice mode becomes "invoice is the only enabled option". | 0.35.0, #619, ADR-0091 |
| D-COM-37 | A default payment method | **A brand setting "default payment method"**, overridable per ticket type; the checkout **pre-selects** it — one choice list with the default checked and one Continue instead of a button per account. | 0.35.0, #617, ADR-0091 |
| D-COM-38 | Mixed carts | **The intersection of every line's allowed methods**, after the existing narrowings (products only → no `on_site`; D-COM-35). Default: the type default the lines agree on among the offered methods: a line without one (a product, a type that left it to the brand) is neutral, the default most lines name wins, a tie goes to the brand default when it is among the tied, else to offer order (operator, 2026-10-23), else the brand default if still offered, else the first offered. **An empty intersection is refused with a hint** naming the items to pay separately; one order per checkout, one account per order. | 0.35.0, #618, ADR-0091 |
| D-COM-39 | Where the type's choice lives in Commerce | **Commerce never reads `RegistrationType`**: the allowed list and the type default travel as scalars on `RegistrationSettlementRequested` (like the sales window) and are stored on the cart line; policy bindings on `settlement_provider` × `registration_type` keep their meaning. | 0.35.0, #616, ADR-0091 |

## Round 13 — tickets of a closed event (2026-10-23, operator)

Reported on 2026-10-23: a buyer could still take back, hand out or re-seat
tickets of past and imported events. On staging all six events are Eventula
imports; SX26 to SX30 are `concluded`, SX31 is imported and upcoming
(`published`, 23 imported tickets, none with a holder). On dev some past events
are still `published` (sx310, SXTest). Nothing in the code asked an event's end
or state before a holder or seat change. The operator answered three things:
the lock **follows the event's lifecycle** ("a way to lock the tickets would be
enough, or to conclude the past events") and uses no clock rule and no import
rule; it **covers holders and seats**; and **organisers may still correct**.
Ships in **0.35.1**. **ADR-0092** records both halves and amends ADR-0085: this
lock is computed from the event's state, not stored as a row on the ticket.

A second topic joined the round the same day (operator, 2026-10-23): a
**capacity bar on the event hero** (D-EVT-16). It is unrelated to the lock and
ships in 0.35.1 as its own slice (#623). Its Platform contract
(`Sales\EventCapacity`) follows the `RowSeating` pattern and is documented in
the Platform SPEC, so the ADR-0093 reserved for it went to the seat card of
Round 14 instead.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-ADM-10 | Holders on a closed event | **Self-service is locked once the event is concluded, archived or cancelled.** The trigger is the lifecycle state, not the end date or the import marker. An imported past event arrives `concluded` and is locked; an imported upcoming event (SX31) stays open until it concludes; a past event that is still `published` is locked by concluding it in the console. The buyer can no longer assign (themselves or someone else), take back or invite, and a claim link opened after closing is refused like an expired one (410). The ticket manager shows "Event is over" in place of those actions. **Organisers may correct:** operator holder changes stay allowed (`ACTOR_OPERATOR` with its permission), and so do system actors. Withdrawing the buyer's own open invitation stays allowed (harmless). | 0.35.1, #621, ADR-0092 |
| D-RES-15 | Seats on a closed event | **The same rule for seats.** Once the event is concluded, archived or cancelled, a buyer or holder cannot pick or change a seat, pick or unbind a seat in a row, or switch rows. The seat picker shows the plan read-only with "Event is over". The organiser's seat tools stay allowed: reserve, place, release, move a row, swap. So do system paths: a release on cancellation or refund, expiring holds. | 0.35.1, #622, ADR-0092 |
| D-EVT-16 | Capacity bar on the event hero | **The `event-hero` block gets a switch "Show capacity"**, off for every existing block (a missing key reads false) and off for a new one. When it is on, the hero shows a percentage bar of **seats taken** against the event's capacity. The figures are the `ticket-stats` block's event-wide sum (`PublicTicketStats`: sold in seats, D-REG-28, against the total), so both blocks always agree. Event reads them through a Platform contract that Registration binds (ADR-0004, the `RowSeating` pattern), and gets null without Registration. No bar when the event has no ceiling, is not publicly listed (`listedPublicly`), or has no types. Rounded down and capped at 100 %, so "100 %" means sold out. | 0.35.1, #623 |

## Round 14 — a card for a seat on the public plan (2026-10-23, operator)

Asked on 2026-10-23: "Can we introduce a seat detail card that's coming up, on
click on a seat? Showing occupation by User + optional row ticket details
following privacy settings on public. User gets a link to the user's profile
page (responsive to its privacy setting as well). The card also should show the
seat's name/label." Until now a visitor to the public seat plan
(`public-seatplan` block, D-RES-07) saw a state in the tooltip and the list and
nothing more; the read-only scene even ignored a tap. The operator answered
three questions the same day: the **row label** is shown **for booked rows
only**, the **profile link** is **resolved per viewer**, and the card is for
**the public seat plan only** (the console's place panel is unchanged). Ships in
**0.35.2** as one slice (#624); **ADR-0093** records the three decisions and
amends ADR-0089 (the profile link is no longer only the guest's) and ADR-0090
(a booked row's label is public).

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-RES-16 | A seat card on the public seat plan | **Clicking or tapping a place on the public seat plan** (the `public-seatplan` block) **opens a card for that place.** The card shows: <br>• the place's **label** (e.g. "A-07") and its category name;<br>• its **state** (free / taken / unavailable, or "Yours" for the viewer's own place);<br>• for a taken place, the **occupant's handle** only when the event's seat-names switch is on and the person opted in (ADR-0089, unchanged), else just "Taken";<br>• for a place of a booked row, **"Row ticket"** with the **row's label** (D-RES-17) and the **group name** (only under the event switch, D-RES-14), plus the holder's handle of a picked seat under the same two opt-ins;<br>• a **link to the occupant's profile** when the viewer may open it (D-RES-18).<br>The card is keyboard accessible: the places are reachable by keyboard with one tab stop and the arrow keys, Enter or Space on a focused place opens the card, Escape closes it and the focus returns to the place; the list of places opens the same card from each label. It is a **popover anchored at the place on wide screens** and a **bottom sheet below the `sm` breakpoint**. The console's own place panel is unchanged. | 0.35.2, #624, ADR-0093 |
| D-RES-17 | Row labels on the public plan | **A booked row's label is public** (amends ADR-0090's "rows are the console's" for booked rows only). The public occupancy's `rowBlocks` gain the row label (`rowLabel`), whatever the event's switch says: it names a row of the hall, not a person. Rows that are not booked stay invisible, so the public plan document still carries no `seatRows`/`seatRowId`. | 0.35.2, #624, ADR-0093 |
| D-RES-18 | The profile link per viewer | **The link follows the profile's own visibility for the viewer** (ADR-0052: public / brand members / same event; a moderated-hidden profile never). This is the attendee list's rule (`OpenableProfiles::among($ids, $viewer, …)`). The shared cached occupancy keeps its guest links. For a signed-in viewer, opening the card asks a small authenticated endpoint (`GET /my/seatplans/{event}/{plan}/profile-links`, `private, no-store`, throttled per account, as the precedent `resources.public-seatplan.mine`) for that viewer's links to the handles on the card. Guests never call it. It answers only for handles that are already public on that plan's occupancy, so it reveals no one the public payload does not already name. | 0.35.2, #624, ADR-0093 |

## Round 15 — a ticket type that occupies nothing (2026-10-24, operator)

Found on prod on 2026-10-24: the event hero's capacity bar (D-EVT-16) does not
show on SX31, and the `ticket-stats` block in event mode cannot show a total.
SX31 has a type "test": invite-only, sale ended, 1 EUR net, `grants: []`
(neither an admission nor a seat), one `approved` registration and no quota. Under
D-REG-26 a type that draws on no quota gives its group no ceiling, so the event
sum read `{"sold":44,"total":null,"available":null}` although the other 15
types all draw on the seat quota "Sitzplätze". The type cannot be deleted
(`DeleteUnusedRegistrationType` refuses any type with registrations). The
operator decided that such a type is not part of the capacity. Ships in
**0.35.3** as one slice (#625).

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-REG-33 | A ticket type that occupies nothing | **A ticket type whose grants hold neither an admission nor a seating grant occupies nothing.** The capacity figures leave it out entirely: neither its sold units nor its lack of a quota count, in every group, with or without a type selection. That covers the event hero's bar and the `ticket-stats` block, which share the figures (`PublicTicketStats`), so they still always agree. Everything else in D-REG-25 and D-REG-26 is unchanged; in particular a type that does grant an admission or a seat and draws on no quota still means "no ceiling". A `ticket-stats` block whose selected types are all of this kind shows nothing, like an empty selection. | 0.35.3, #625 |

## Round 16 — follow-ups from 0.35.x (2026-10-24, operator)

Four loose ends from the 0.35.1 to 0.35.3 releases, bundled into patch
**0.35.4** (operator, 2026-10-24: "it can go into a patch release"). The list
view of the public seat plan still links a handle as a guest would, although the
seat card resolves the link per viewer (D-RES-18). A past event that is still
`published` can only be locked (D-ADM-10, ADR-0092) by concluding it, and
`ConcludeEvent` accepted `running` only, so the console made the operator
"Start" an event that was over first. The ticket-stats editor's type picker
still offers the types D-REG-33 leaves out of the figures, which then never
show. And #605: the Agenda projection of a competition looks its row up by more
columns than its unique index covers and fails on a re-announcement. Each is one
slice with its module's `SPEC.md` and `TODO.md`; no ADR is needed.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-RES-19 | Profile links in the public seat plan's list view | **The list view links handles per viewer, like the seat card (D-RES-18).** It uses the same authenticated `profile-links` endpoint, asked once for the handles on the visible list (≤ 25 per call, batched), never for guests. On failure the guest links stay. | 0.35.4, #627 |
| D-EVT-17 | Concluding an event that is over | **"Conclude" is legal from `published` and `announced` too, once the event's end has passed** (wall clock in the event's zone, ADR-0027), not only from `running`. It goes in one step, without a separate Start, and emits the same `EventConcluded` as today. That closes the event for self-service (ADR-0092). Before the end, `published`/`announced` still cannot conclude. The console's lifecycle actions offer "Conclude" for such an event. | 0.35.4, #628 |
| D-REG-34 | Grantless types in the ticket-stats editor | **The `ticket-stats` block's type picker no longer offers types that grant neither an admission nor a seat** (`RegistrationType::occupiesCapacity()`, D-REG-33), because they never show. A stored block that already selects only such types keeps rendering nothing, as today. | 0.35.4, #626 |
| D-AGD-10 | Agenda projection lookup (#605) | **`ProjectProgrammeCompetition` finds its row by the unique key `competition_id` alone** and overwrites brand and facts from the event. A concurrent insert is caught as a unique violation in a savepoint and turned into an update. Same shape as `ProjectEventSchedule` (!166). Check the other projections for the same flaw and list them. Fix only Agenda's here; for other modules, say "noted" in the MR. | 0.35.4, #605 |

## Round 17 — small fixes from the backlog triage (2026-10-24, operator)

The backlog triage of 2026-10-24 found five open items that are small and
already specified. The operator: "Small ones as 0.35.5". Two of them needed a
choice and have rows below: the two default roles that are broader than the
module's own separation of duties (#135), and the map links for places (#463).
#217 (instants in Data classes), #365 (the missing "Messaging off" test of the
call to play) and #367 (the waiting-room counter key) are fixes of what their
issues already decided and need no row.

D-CNT-10 and D-CMP-51 amend D-CMP-23, which split Competition's default roles
and closed #135 for that module only: Tournament Admin still held all nine
capabilities then. `permissions:sync` already leaves a role alone once an
operator saved it (`customized_at`, ADR-0045), so neither row needs a new
sync mechanism, only a test that shows the rule.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-CNT-10 | Default role "Content Editor" | **The default set is listed explicitly and no longer holds `content.publish-entries`.** Publishing stays with Brand Admin (all permissions) and any role an operator grants it to. `permissions:sync` updates the role only where it still equals the shipped default; a role an operator edited is left alone, and the slice must show this with a test. | 0.35.5, #135 |
| D-CMP-51 | Default role "Tournament Admin" | **The same for `competition.correct-results`.** Result correction stays with Brand Admin and with roles an operator grants it to; the Tournament Desk role already lacks it. Same `permissions:sync` rule and test. | 0.35.5, #135 |
| D-EVT-18 | Map links for places | **"Open on map" offers a choice.** It covers the venue, the entrance, parking and loading zones, everything that uses `mapsUrl()` today. <br>• **Main link:** on Android a `geo:` URI with the place name as label (the system app picker); on iOS an Apple Maps link; on desktop OpenStreetMap in a new tab. The device is told by the client. Without JavaScript the link stays OpenStreetMap. <br>• **Small menu "Open with …":** OpenStreetMap, Google Maps and Apple Maps, shown everywhere. <br>• **Privacy:** no third party gets a request until the person picks it, and the page loads nothing from Google or Apple. | 0.35.5, #463 |

## Round 18 — mail in strict clients (2026-10-24, operator report)

A user reported that Konventix mail looks broken in Proton Mail (relayed by the
operator, no screenshot). The branded layout filled the header with the theme's
accent, a CSS Color 4 string such as `hsl(0 0% 9%)` that Outlook's Word engine
and several webmail sanitizers do not read; a header that loses its background
turns white, and for a dark accent the white logo variant then sits on white.
The fix converts the colours and gives old engines their fallbacks (#629). The
one choice in it, the mail's relation to a client's dark mode, has a row; no ADR
is needed, ADR-0048 point 4 stands.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-MSG-12 | Colours and scheme of a mail | **A mail wears plain `#rrggbb` and is light-only.** The header's accent and text colour are converted from the theme's tokens by `MailColor`; if either does not parse, both fall back to the catalogue pair. Every coloured box repeats its background as `bgcolor`. The layout declares `color-scheme: light` (meta only, no `<style>` block), so a client's automatic dark mode leaves the brand's colours alone; a dark variant of the mail is not built. Links in the body copy that carry no style of their own are `#1d4ed8`, underlined (6.7:1 on the white body cell), not the brand accent, which may be pale. | 0.35.6, #629 |

## Round 19 — showcase demo brand and module introductions (2026-10-25, operator)

Orga members of a LAN-party association are to learn, test and practise
Konventix on the **staging** instance before their next event, with the repo
docs at hand; they get the Brand Admin role on a demo brand, some also Operator
Admin. The demo seed could not serve them: `konventix:seed` always runs
`db:seed` (the dev operator, the `dev` brand, `admin@konventix.test`) and seeds
brands by slug over whatever it finds, which is not safe on a real instance.
Release **0.36.0** adds a separate showcase brand, seeded by its own option,
with one event per lifecycle stage and every module in use, and a short
user-facing introduction per module that points at it. The foundation slice
(#631) builds the command and the contract; module slices fill it in. No ADR is
needed: the seed stays a development and staging tool (ADR-0049 point 4).
Release **0.36.1** adds `--reset` and the scheduler guard (D-DEMO-07, D-DEMO-08)
after the first staging run stopped half way (#644).

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-DEMO-01 | Where the showcase lives | **A separate brand "Konventix Demo" (`demo`), seeded by `konventix:seed --showcase`.** Additive and safe on a real instance: it touches only the brand with the slug `demo` (created by it, or an existing one whose primary host is `--host`, otherwise it refuses), the accounts it creates, rows owned by that brand and per-subject rows of its own accounts. It never runs `db:seed`, never creates the dev operator, the `dev` brand or the dev logins, and never changes another brand. It takes the sole operator, or `--operator=<ulid>` when there are several, and refuses when there is none. On its own it seeds nothing else; with `--default` it runs after the default set. | 0.36.0, #631 |
| D-DEMO-02 | Which events the brand shows | **One event per lifecycle stage:** archived, concluded, running ("Live"), published with sales open ("Vorverkauf"), announced, draft and unlisted ("Planung"), cancelled ("Turniertag"). Everything is seeded while the event is open; **the closing transitions run last** (conclude, archive, cancel), because closing locks tickets and seats and closes chat rooms. Past events are seeded under a travelled clock, so their timestamps read like history. | 0.36.0, #631 |
| D-DEMO-03 | The live edition | **A realistic three-day event** (yesterday 10:00 to tomorrow 18:00), its slug carrying its start date. A re-run concludes a live edition whose end has passed and adds a fresh one when none covers today (operator 2026-10-25). | 0.36.0, #631 |
| D-DEMO-04 | Who logs in | **Seven personas share one generated password,** printed once by the run that creates them; `--reset-persona-password` issues a new one. About 150 bulk demo accounts have no usable password. All demo addresses are `@demo.konventix.invalid` (operator 2026-10-25). | 0.36.0, #631 |
| D-DEMO-05 | Where it runs | **Staging is seeded by the release owner after the dev review** (operator 2026-10-25). The command refuses to run in production, whatever is answered to a prompt. | 0.36.0, #631 |
| D-DEMO-06 | Operator-wide settings | **The showcase never changes operator-wide settings:** footer, operator legal texts, theme catalogue, console favorites, operator mail and bounce settings, support escalation, API tokens, login providers, the operator's address and VAT. Operator-level features (API tokens, escalation, login providers) are documented in the module introductions, not seeded. | 0.36.0, #631 |
| D-DEMO-07 | Starting the showcase over | **`konventix:seed --showcase --reset` removes the showcase brand completely and seeds it again** (operator 2026-10-26, after the half-finished staging run). It removes the `demo` brand, its events, the showcase accounts (`@demo.konventix.invalid`) and every row that references them, found from the schema rather than from per-module lists: every ULID column, Pennant's scope, the `*_id` half of polymorphic pairs, to a fixpoint, deleted in one transaction along the foreign keys. A row of the brand that names an account outside the showcase (an orga member's membership, role or test purchase) goes with the brand; the account stays, and the summary lists who held a role there so the operator can grant it again. It refuses, deleting nothing, when a showcase row is shared with another brand, another brand's event or an operator setting, and it never deletes an account outside the showcase. The brand's media go through `PurgeBrandMedia`, export archives with them; invoice and credit-note PDFs stay (ADR-0031). Without a demo brand it seeds like `--showcase`. | 0.36.1, #644 |
| D-DEMO-08 | A live scheduler | **The showcase refuses while a scheduler runs on the instance** (operator 2026-10-26): the scheduler acts on the real clock while the seed works under its travelled one, and on staging it closed a competition signup mid-run. "Runs" is the heartbeat of `health:schedule-check-heartbeat` younger than three minutes. On a cluster the scheduler role is paused for the run (`kubectl -n <ns> scale deploy konventix-scheduler --replicas=0`, seed, `--replicas=1`); `--ignore-scheduler` skips the check where the operator knows it is safe (a local `composer dev`). | 0.36.1, #644 |
| D-DOC-01 | Module introductions | **User-facing pages `docs/guide/{de,en}/modules/<module>.md`, mirrored one to one,** each ending with "Auf der Demo-Brand ausprobieren" / "Try it on the demo brand"; the README links them. | 0.36.0, #630 |

## Round 20 — abandoned checkouts and notification chains (2026-11-02, operator interview)

Source: operator interview of 2026-11-02 and GitLab #649. A read-only look at
one production instance (2026-10-14 to 2026-11-02) found 26 orders, 22 paid and
4 cancelled, and all 4 cancellations were abandoned Stripe checkouts. They
produced 119 urgent operator mails and 119 in-app notices to 17 people, plus
buyer mails ("payment failed", "registration cancelled") for people who had
only clicked a ticket type; one buyer was mailed about an order they had
replaced with a paid one two minutes later. It is the pattern Support had
before #464 (68 mails to 17 admins on 2026-10-14), and Commerce fans out to
every role holder at nine places for ten notice kinds (`OperationsNoticeKind`).
The operator's answer has two halves: an abandoned checkout is not an order and
not a payment failure (D-CHK, ADR-0094), and operator notices belong to
Messaging as chains with an on-call plan (D-NTF, ADR-0095). Release **0.37.0**,
everything in one go.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-CHK-01 | Terminal state `abandoned` | **A separate end state "Checkout abandoned", distinct from `cancelled`.** The grace-period sweep sets it when the order is `pending`, has no successful payment, no invoice and no payment booked by a person (ADR-0081, #619), and every payment attempt ended with an abandon reason (Stripe `checkout_expired`, Mollie `expired`/`canceled`, Unzer `canceled`, `superseded`) or there was none. A real failure (Stripe `async_payment_failed`, Mollie `failed`) still ends as `cancelled`, as today. | 0.37.0, #649 |
| D-CHK-02 | An abandon is not a payment failure | **Abandon reasons no longer raise `PaymentFailed` but `PaymentAttemptAbandoned`:** no buyer mail, no operator notice, its own metric. When the buyer starts a new session for the same order, the previous attempt becomes `superseded` (Stripe: the session is ended actively through the API; Mollie and Unzer: only marked). | 0.37.0, #649 |
| D-CHK-03 | No buyer mails on abandon | **No `commerce.payment-failed` for abandon reasons; no `registration.cancelled` for `cart_expired` / `cart_line_removed` when the registration was never paid.** A real failure mails the buyer at most once per order. | 0.37.0, #649 |
| D-CHK-04 | No mail before an instant payment | **`registration.submitted` is not sent when the next step is `pay`** (`on_payment` + `instant`); **`commerce.order-confirmation` is not sent for hosted PSPs** (Stripe, Mollie, Unzer). After the payment both of today's mails stay (`registration.confirmed`, `commerce.invoice-paid`). Invoice, bank transfer, on-site and approval flows are unchanged. | 0.37.0, #649 |
| D-CHK-05 | Hidden by default | **The admin order list, "My orders" and the registration lists hide abandoned checkouts** (and the never-paid registrations ended by the cart) by default; a filter "Abandoned checkouts" shows them. Statistics do not count them as cancelled; the metric counts them separately. | 0.37.0, #649 |
| D-CHK-06 | Retention of 30 days | **Deleted daily after 30 days.** Commerce deletes the order, its lines, discount lines, payment attempts, cart and cart lines. Registration deletes the matching never-paid registrations and announces `RegistrationPurged`; the projections clean up. Nothing is deleted once money arrived (also unapplied), an invoice or a credit note exists. 30 days is above the 7-day window of the payment reconciliation (`PENDING_MAX_AGE_DAYS`). | 0.37.0, #649 |
| D-CHK-07 | Existing data | **An idempotent one-off command (with `--dry-run`) moves cancelled cart orders that meet D-CHK-01 and have neither invoice nor credit note to `abandoned`.** On the production instance that is exactly the four known orders. | 0.37.0, #649 |
| D-NTF-01 | Who owns chains | **Messaging owns notification chains** (stages, groups, targets, the clock with night pause, stop on reaction, once per stage, recipient guard, audit, history). The Support escalation (#464) moves there and its behaviour stays: D-ESC-01..12 remain valid. | 0.37.0, #649 |
| D-NTF-02 | Notice types | **Modules register notice types with Messaging, like topics:** key, label, topic, template, default chain, default delivery mode, a contract for visibility ("who may see the case"), reaction and payload. Payload and texts stay with the module (ADR-0048 point 3). Messaging reads no foreign tables (ADR-0004). | 0.37.0, #649 |
| D-NTF-03 | Scope of a chain | **Chains are kept per operator and notice type;** a stage may optionally be limited to brands. | 0.37.0, #649 |
| D-NTF-04 | Reaction is acknowledging | **For notices without a case of their own, the reaction is "acknowledge":** a button in the in-app inbox, on the admin page and as a signed link in the mail. The first acknowledgement stops further stages and is visible to the other recipients ("acknowledged by X at HH:MM"). Support keeps its reactions (seen, assigned, reply, state change). | 0.37.0, #649 |
| D-NTF-05 | Delivery mode | **Per notice type:** `chain` (at once, or after the stage delay) · `daily summary` · `in-app only` · `off`. | 0.37.0, #649 |
| D-NTF-06 | Default chain for Commerce notices | **Without configuration (like D-ESC-08):** stage 1 = holders of `platform.access-admin` of the operator, at once; stage 2 = holders of `commerce.manage-products` of the brand, after 240 min, with night pause. | 0.37.0, #649 |
| D-NTF-07 | Daily summary | **Sent at 08:00 in the brand's time zone to the people of stage 1 of that notice type's chain;** it is skipped when there is nothing to report. | 0.37.0, #649 |
| D-NTF-08 | New notice type `commerce.checkout-abandoned` | **Default delivery mode `daily summary`:** count, total, the list of buyers with repeated abandons and no later purchase (at least 2 abandoned checkouts or at least 3 payment attempts) and a link to the filter. No single notice for repeated abandons. | 0.37.0, #649 |
| D-NTF-09 | Scope of the switch | **Support and all 10 Commerce notice types** (StockExhausted, PaymentFailed, PaymentReconciled, PaymentReversed, DisputeOpened, PaymentUnapplied, UnitRefundFailed, SweepCancelledUnsettled, LegacyPaymentReversal, DeferredOrderPlaced). Admission (`AuthorizesHolderChange`) and `messaging.dunning-notice` follow in an issue of their own. | 0.37.0, #649 |
| D-NTF-10 | On-call plan in Messaging | **One plan per operator, without areas:** a weekly pattern (weekday, start, end, people) plus exceptions (swap, holiday, event weekend). A new stage target "on call" is resolved when the stage fires. | 0.37.0, #649 |
| D-NTF-11 | A gap in the plan | **When nobody is on call the stage counts as reached with nobody notified.** That is logged in the history and the next stage follows at once. The stage's night pause also applies to the target "on call" (a switch per stage, like D-ESC-04). | 0.37.0, #649 |
| D-NTF-12 | Independent of metric alerting | **Independent of the alerting in VictoriaMetrics/vmalert,** which gets rules and chains of its own; the alert of D-SUP-10 stays. | 0.37.0, #649 |
| D-NTF-13 | Release | **All of it in 0.37.0, no earlier patch.** Production after the staging test and on the operator's go, also during the SX31 sale (until 2026-11-20). | 0.37.0, #649 |

ADR-0094 records D-CHK (amends ADR-0047 and ADR-0057 point 9); ADR-0095 records
D-NTF (amends ADR-0041, replaces the Support-only model of the design of
2026-10-15).

## Round 21 — tests across module boundaries (2026-11-02, operator)

Source: operator decision of 2026-11-02 while reviewing #321 (MR !239). The
ADR-0004 guard in `tests/Unit/ArchitectureTest.php` never read a test file,
because Pest files declare no namespace. Switching it on would have flagged
1051 existing imports in 560 test files. The operator settled the rule instead.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-PLT-25 | Tests and module boundaries | **Tests are exempt from the ADR-0004 import rules:** integration tests may build state through other modules' factories, models and enums. The exemption is explicit, by path, in `ArchitectureTest`, which takes a file's module from its path; the import guards judge `src/` only, and a guard test fails if any `src/` file is unscanned or mis-attributed. ADR-0004 amended; rule in `.ai/rules/src.md`. | 0.37.0, #321 |

## Round 22 — an MCP server for AI clients (2026-11-04, operator)

Source: operator decisions of 2026-11-04 on GitLab #651 (ADR-0096). Moved from
0.38.0 to 0.39.0 the same day.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-MCP-01 | Scope | **Everything the token API covers, reading and writing, without a mandatory dry run.** Where `/v1` knows a dry run or an idempotency key, the tool takes the same as an optional argument. | 0.39.0, #651 |
| D-MCP-02 | Authorization | **OAuth 2.1 from the start**, per the MCP authorization specification: PKCE, dynamic client registration (RFC 7591), authorization server metadata (RFC 8414), protected resource metadata (RFC 9728). Claude Desktop, Claude Code and claude.ai connectors connect without a hand-copied token. | 0.39.0, #651 |
| D-MCP-03 | Authorization server | **Konventix is the authorization server itself** (Laravel Passport, as `laravel/mcp` foresees). Sign-in through the normal Konventix sign-in, console OIDC included; the consent page lives in Konventix. | 0.39.0, #651 |
| D-MCP-04 | Principal | **The consenting person, with exactly their roles per brand and operator.** A removed role takes effect at once. The audit trail names the person and the OAuth client. | 0.39.0, #651 |
| D-MCP-05 | Tool registration | **Explicit release per module.** Each module registers its tools itself (like `routes/api`): name, description, Data class as schema, the Action or Query called. Nothing is released automatically. | 0.39.0, #651 |
| D-MCP-06 | Host | **A separate MCP host per operator** (`operators.mcp_host`, like `api_host`). A host is exactly one of brand, console, API or MCP. Transport is Streamable HTTP. | 0.39.0, #651 |
| D-MCP-07 | Release | **0.39.0.** (Moved from 0.38.0 on 2026-11-04; 0.38.0 belongs to the load-time work following #460.) | 0.39.0, #651 |

## Round 23 — Grand Prix: races with n drivers (2026-11-04, operator)

Source: operator decisions of 2026-11-04 on GitLab #652, made while the Mario
Kart championship of the showcase (#646) was built as a Leaderboard and its
limits showed: no lobbies, no finishing order, no points table, and a tie at the
cut that was decided by an entrant ID. A new stage format `grand_prix` runs races
with n drivers. Released with **0.39.0** together with the switch of the showcase
(#646).

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-CMP-52 | A new stage format | **`grand_prix`.** A stage consists of races with n drivers (a race is a match with n participants), lobby size n from 2 to 16. The overall table of the stage sums the points of all races. | 0.39.0, #652 |
| D-CMP-53 | Result unit | **Chosen per stage:** *placement per race* (the finishing order is reported, the points come from the stage's points table) or *points per Grand Prix* (the point sum of a cup per driver, as on the Mario Kart result screen). | 0.39.0, #652 |
| D-CMP-54 | Lobby composition | **Chosen per stage:** *fixed groups* (drawn or seeded at the stage start, snake from the previous stage; all races in the same lobby) or *reshuffled for every race* (random or by the current standings, so equally strong drivers race together). | 0.39.0, #652 |
| D-CMP-55 | Advancing | **The best k of each lobby plus fill-ups from the best of the rest,** so the next stage has full lobbies. k and the number of fill-ups are set per stage. With reshuffled lobbies the overall table counts. A tie at the cut is shown and decided by the organizers, never by entrant ID. | 0.39.0, #652 |
| D-CMP-56 | Release | **0.39.0** (not 0.37.2, because 0.38.0 and 0.39.0 were already running). #646 moves the showcase to the format in the same release; staging is reseeded afterwards on the operator's go. | 0.39.0, #652, #646 |

Details settled at implementation (the issue's proposals, changed or filled in):

- **Points tables:** templates Mario Kart 8 (15, 12, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1), F1 (25, 18, 15, 12, 10, 8, 6, 4, 2, 1), linear (n … 1), or free; places beyond the table score 0.
- **Tiebreakers,** in this order: points, wins, count-back of the places, the place in the last race, the organizers' ruling.
- **DNS and DNF are one status** (empty score: last place, 0 points), changed from the proposal of two statuses (ADR-0097 point 2).
- **A field that does not divide evenly** gets `ceil(F / n)` lobbies of at most n, sizes one apart, instead of being refused.
- **Showcase:** three stages (24 → 12 → 4), not two: the intermediate round is where the fill-up shows.

ADR-0097 records D-CMP-52 … D-CMP-56 (supplements ADR-0019).

## Round 24 — event badges: a pre-printed A6 and a label on demand (2026-11-04, operator)

Source: operator interview and decisions of 2026-11-04 on GitLab #655. A visitor
wears a lanyard with two parts: a pre-printed A6, the same for everyone and made
outside Konventix, and a label with their own details that is printed when they
arrive and stuck on. Konventix is the data source; a Raspberry Pi with a label
printer fetches the labels and prints them. D-BDG-01 … D-BDG-10 were settled on
the day the issue was designed, D-BDG-11 and D-BDG-12 later that day, D-BDG-13
that evening. Release **0.38.0**; the lanes and the print switch (D-BDG-12,
D-BDG-13) came with **0.38.1**.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-BDG-01 | What a badge is | **A pre-printed A6 plus a label on demand.** Both are handed out with a lanyard at the entrance. No print-at-home. The pre-printed A6 is produced outside Konventix. | 0.38.0, #655 |
| D-BDG-02 | Konventix and the printer | **Konventix is the data source; the printer is not part of it.** A client on a Raspberry Pi fetches the labels and prints them. (The client moved into its own repository, `konventix/label-station`, the same day.) | 0.38.0, #655 |
| D-BDG-03 | What the label shows | **The visitor chooses:** username, name, seat, ticket type, social handles, plus a profile QR to `/u/{username}`. **No entrance token on the badge or the label:** a badge is worn openly, the token stays on the ticket. | 0.38.0, #655 |
| D-BDG-04 | Connect | **By request and acceptance.** The QR opens the profile with a "Connect" button; the connection exists once the other person accepts. | 0.38.0, #655 |
| D-BDG-05 | What a connection brings | **A contact list per event and each other's social handles,** visible even where the profile hides them. No direct messages. | 0.38.0, #655 |
| D-BDG-06 | The back of the badge | **Event information of the organiser and the published agenda,** on the pre-printed A6 (the label sticks on the front only). | 0.38.0, #655 |
| D-BDG-07 | Release | **0.38.0, together with the load-time work (#653).** | 0.38.0, #655 |
| D-BDG-08 | Printer and label | **Dymo LabelWriter 550, label 101 x 54 mm** (Dymo 99014, large name badge). | 0.38.0, #655 |
| D-BDG-09 | Crew | **The same pre-printed A6 and the same label;** only the ticket type differs and shows the role. | 0.38.0, #655 |
| D-BDG-10 | No print template | **Konventix provides none.** The organiser designs the pre-printed A6 with its back outside Konventix and keeps an area of about 103 x 56 mm free for the label. | 0.38.0, #655 |
| D-BDG-11 | When the label prints | **Directly at the first check-in.** The staff check in through the entrance PWA, take the label from the printer and hand out the badge. No extra action in the PWA. | 0.38.0, #655 |
| D-BDG-12 | A switch per station | **"Print on check-in" per station** (console: Entrance, Label stations), on by default. Off means test labels and reprints only. | 0.38.1, #655 |
| D-BDG-13 | Lanes | **A checkpoint (entrance location) can have lanes.** A scanner can be assigned to a lane; a printer to a lane or to the whole checkpoint (all lanes). Both optional; without an assignment the behaviour stays that of the checkpoint. | 0.38.1, #655 |

ADR-0098 records D-BDG. In the build, the routing of D-BDG-13 is: the printers of
the scanner's lane, else the checkpoint's all-lanes printers, else its lane
printers, else the event-wide printers; the least busy online printer of a set
wins, and a label is never failed over to the next set (the issue text
said "the failed one gets no new jobs while another is reachable"; the build
holds the label at its set instead, with one exception: an online all-lanes
printer of the checkpoint takes over from an offline lane printer).

## Round 25 — the door app's own PIN lock (2026-11-05, operator)

Source: GitLab #657, decided by the operator on 2026-11-05 after a field test on
a Galaxy Tab A6. Door tablets run unattended and pass through many hands. The
door app gets its own lock screen. D-LCK-01 … D-LCK-04 are the operator's
decisions; D-LCK-05 … D-LCK-10 are the defaults taken for the build and are open
to revision. Not in 0.39.1 (frozen); it ships in a later release.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-LCK-01 | What is locked | **Everything.** A full lock screen: nothing in the door app works until the PIN is entered. Everyone working the door knows the PIN. Leaving the browser is not preventable by a web app; the tablet's screen pinning covers that. | #657 |
| D-LCK-02 | How strong | **A barrier against accidents and casual misuse, not strong security.** The tablet checks the PIN itself, offline, so whoever holds the tablet also holds the salt and the hash. Console, guide and lock screen say so and do not claim more. | #657 |
| D-LCK-03 | Where the PIN lives | **Per device, set in the console** on the Devices tab. The server stores only a random salt, an iteration count and a PBKDF2-HMAC-SHA256 hash (100 000 rounds, chosen to stay at or under about a second on a 2016 tablet), never the PIN. They travel to the device in the authenticated delta (`lock`), so a later change of the count works. Older door clients ignore the key. Neither PIN nor hash is logged or audited. | #657 |
| D-LCK-04 | Triggers | **A lock button on the scan screen and the idle time.** | #657 |
| D-LCK-05 | Optional, shape and idle time | **The PIN is optional per device;** without one there is no lock button and the door never locks. 4 to 8 digits. Idle time per device next to the PIN: off, 1, 5 or 15 minutes, default 5. A touch, a key or a scan counts as activity. | #657 |
| D-LCK-06 | Authorization and audit | **Like the Devices tab's other actions** (`manage-checkpoints`); setting, changing, removing the PIN or changing the idle time is audited (`admission.entrance-device.lock-changed`) without the PIN, salt or hash. | #657 |
| D-LCK-07 | Console changes reach the door | **At its next sync.** A removed PIN unlocks the door by itself, a changed PIN applies from then on, an offline door keeps the old PIN. That is also the answer to a forgotten PIN: change or remove it in the console. | #657 |
| D-LCK-08 | While locked | **Camera rests, keyboard-wedge input is ignored (a scanner's burst on the lock screen is thrown away, not counted as a try), no sheet, search, undo, reset or update is reachable.** Background sync keeps running, so queued scans upload and PIN changes arrive. | #657 |
| D-LCK-09 | Persistence and wrong tries | **The locked state is kept in the door's IndexedDB** and survives a reload, a browser restart and the update reload. The wipe (revocation, Reset device) clears it; the pairing screen is never locked. **After 5 wrong tries a 30-second wait,** persisted; the count starts again after the wait. | #657 |
| D-LCK-10 | No secure context | **If a PIN is configured but `crypto.subtle` is missing (a page that is not HTTPS or localhost), the door behaves as if it had no lock** and says so on the scan screen. Chosen so that staff can never be locked out for good by something they cannot fix at the door. A door locked before it lost `crypto.subtle` unlocks. | #657 |

ADR-0033 and the entrance PWA design carry short amendments (D-ENT-02 said "no
PIN" about who operates the device; the lock is a shared device lock, not a
personal login).

## Round 26 — the crew list: entry to the whole event, a matrix without roles (2026-11-05, operator)

Source: GitLab #661, decided by the operator on 2026-11-05 after #134 had given crew tickets a window of shift
start minus 2 h to shift end plus 2 h. The operator's words: "A crew member gets entry to the event." Nothing
about hours and breaks. D-CRW-01 and D-CRW-05 … D-CRW-07 are the operator's decisions; the rest are the defaults
taken for the build and are open to revision. This replaces the window half of #134 (D-STF-01 stays for who is
crew; `CrewValidityWindow`, `MoveCrewAdmissionWindows` and their listeners are gone). The revocation half stays.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-CRW-01 | What a crew ticket is | **One ticket per person and event, valid for the whole event: no hours, no windows, no break rules, at any time of day, and not held to the event days** (crew arrive for build-up before the doors open). One QR code, however many shifts. The role is `crew`; the badge-role field of the shift editor is gone, the column `shift_roles.admission_role` stays for now and no longer reaches the ticket. | #661 |
| D-CRW-02 | Who is crew | **Staffing decides, in one table `crew_members`.** A person is crew when a lead added them by hand or when they hold an active assignment (accepted or completed). A shift makes the row and the team cell; when the last assignment of a person who was not added by hand ends, the row goes. Staffing announces only `CrewMemberAdded` and `CrewMemberRemoved`; Admission reacts and never reads Staffing's tables (ADR-0004). `AssignmentAccepted`, `AssignmentReleased` and `ShiftChanged` stay for other listeners (the public crew cache) but Admission no longer listens to them. | #661 |
| D-CRW-03 | Removing | **Removing a person revokes the ticket, also after a check-in.** A person who still holds shifts of the event has them released first (the console says so before it asks). Taking a person out of a team keeps them on the list and keeps the ticket; it is refused while a shift of that team holds them. | #661 |
| D-CRW-04 | The matrix | **A row per person, a column per team, the cell is what the person does there, as free text** of at most 60 characters. "Leitung", "Vertreter" and "Mitglied" are suggestions, not an enum, and give no right. An empty cell means not in the team. No nested teams, no availabilities, no people without an account, no carrying a crew over from an earlier event. Small events need no team and no shift: a person can be on the list alone. Teams can be created from the matrix. | #661 |
| D-CRW-05 | No mail | **Nobody is told when they are added.** Crew from shifts get no mail either (checked in #659). | #661 |
| D-CRW-06 | The public crew section | **Shows the list too, with the same opt-in and handle, without the function.** The crew in no team form one group of their own ("Further crew"). "On duty now" stays a fact about shifts. | #661 |
| D-CRW-07 | The label | **The function does not go on the label.** The role `crew` stays (D-BDG-09). | #661 |
| D-CRW-08 | Rights | **No new capability.** Reading is `staffing.view-roster`, writing `staffing.manage-assignments`. Every change is audited (`staffing.crew-added`, `crew-removed`, `crew-team-set`, `crew-team-removed`). Adding is limited to members of the brand, as a placement on a shift is. | #661 |
| D-CRW-09 | Existing data | **Two idempotent commands, run by the operator after the deploy, each with `--dry-run`:** `staffing:backfill-crew-list` (active assignments become list rows and cells; events that are over get their rows without a ticket) and `admission:normalize-crew-tickets` (windows cleared; a person with several crew tickets of one event keeps one, the rest are revoked). The survivor is chosen to disturb least: one with a ticket lock, then one with a check-in, then the earliest minted QR code, then one with a printed first label, then the oldest. A printed first label of a revoked duplicate moves to the survivor so it prints no second badge. Nothing is sent, nothing is deleted. | #661 |

D-ENT-02's crew list on the door (name tags) is the same list: `EventCrew` now
reads "a ticket with no registration" instead of "a ticket with an assignment".
ADR-0033 carries the door's side (crew are not held to the event days; the delta
carries `crew_admissions`).

## Round 27 — 0.40.0: confirming event state changes, crew re-entry, the token API's reach (2026-11-05, operator)

Source: GitLab #659, #661 to #666, #672, decided by the operator on 2026-11-05. #672 followed a misclick that
started SX31 on staging 15 days early, with no way back in the console. D-CRW-11 is a default taken after an
independent review of #661 and is open to revision.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-EVL-01 | Confirming a state change | **Every event state change opens a dialog** naming the event, its date and what will happen. Focus starts on Cancel, so a second click or Enter does nothing. | #672 |
| D-EVL-02 | The one-way changes | **Conclude, Cancel and Archive also need the event's name typed.** Cancel's reason code moves into the same dialog. | #672 |
| D-EVL-03 | Starting early | **Start warns when the event begins more than a day away**, and does not block it. | #672 |
| D-EVL-04 | Undoing a start | **A running event can go back to published**, with a confirmation and an audit entry. Check-ins already recorded stay. Conclude, Cancel and Archive stay one-way. | #672 |
| D-CRW-10 | Crew and the re-entry rule | **Crew are exempt.** Under `once_only` and `once_per_day` a crew member can step out and back in. Check-ins are still recorded, revoked tickets are still refused, guests keep the rule. A door that has not synced behaves as before. | #661 |
| D-CRW-11 | Who is crew, narrowed | **Only an accepted assignment makes crew,** not a completed one, so a removed person cannot come back through a finished shift. Narrows D-CRW-02; nothing sets `Completed` today. | #661, default |
| D-V1-01 | State-change paths in `/v1` | **The colon form, `shifts/{shift}:publish`,** in every module. Commerce's `coupons/{coupon}/disable` stays, because it has been released since 0.23.0. | #659, #662 |
| D-V1-02 | Who may list disciplines through the API | **`manage-competitions` may read them too,** so that role can create a competition on its own. Writes and the console pages keep `manage-disciplines`. | #666 |
| D-V1-03 | Which modules join `/v1` and MCP, and how far | **Agenda, Content, Sponsoring, Competition's planning, Messaging read-only.** Publishing content mails nobody unless the call says `notify: true`. Logos are uploaded in the console, the API picks from a media list. Messaging never returns mail text. Competition's tournament desk stays out. Newsletter is dropped, its module is empty. Access follows roles only. | #662 to #667 |
| D-V1-03a | Amendment to D-V1-03: logos through the API | **Logos can be uploaded through the token API** (`POST /v1/brands/{brand}/media`, multipart, over the console's `UploadMediaItem` and one shared rule set, 10 MB, no SVG; own rate limit; audited; no dry run). It is API-only, with no MCP tool. Gallery images (30 MB) stay out: the API host's ingress caps bodies at 12 MB. | #736 |
| D-V1-04 | Sponsor Manager and media | **The default role gets `platform.view-media`,** so it can pick a logo through MCP. `DefaultRole::of()` now accepts `platform.*`, and ADR-0045 says so. | #664 |
| D-EVL-05 | Auditing state changes | **Every event state change writes an audit entry naming who did it.** A replay that rebuilds read models writes none. | #672 |

## Round 28 — searching the console: a command palette over every module (2026-11-05, operator)

Source: GitLab #677, decided by the operator on 2026-11-05 with a clickable prototype. An inventory of the modules
found no shared search, only each module's own `ilike` queries. Nothing is built yet; the design is ADR-0099. D-SRC-14 records the reading of "profiles on the Operator Brand", since no such term exists in the code. D-SRC-15 is a default taken from measurements and is open to revision.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-SRC-01 | The sidebar field | **Typing filters the menu, Enter or a new button in the field searches.** | #677 |
| D-SRC-02 | The look | **A command palette, with an option to open the search as a page.** | #677 |
| D-SRC-03 | Inside the palette | **Results follow typing:** a 300 ms pause, from 2 characters, limited per person. | #677 |
| D-SRC-04 | An external engine | **Not in the first version, it can come later.** The interface only knows result rows, so what is behind them can be replaced. | #677 |
| D-SRC-05 | First delivery | **In 0.41.0, all together:** per-module search, `pg_trgm` for typos and parts of words, Postgres full text for long text. | #677 |
| D-SRC-06 | Finding people | **As on the list pages:** name, username and email for whoever may read that list, and a result shows what that list shows. Support stays unsearchable by reporter address. | #677 |
| D-SRC-07 | Logging | **Who, when and how many, when personal data came back. Never the search term.** | #677 |
| D-SRC-08 | Default scope | **Everything the person may see.** An operator-level person searches all brands, a brand-level person the active brand. Filters narrow it. | #677 |
| D-SRC-09 | First version covers | **Core, planning and content, support and assets** (the list is in #677). Logs come later. | #677 |
| D-SRC-10 | Token API and MCP | **Later.** The sources can serve a tool once the production MCP decisions are made. | #677 |
| D-SRC-11 | Orders of erased accounts | **As on the Orders page.** The legal question stays with the operator. | #677 |
| D-SRC-12 | Keyboard shortcuts | **The keys other sites use, so people recognise them:** `?`, `/` and `s`, `Ctrl/Cmd+K`, `Esc`, `g` plus a letter; later `j`/`k`, `e`, `n`. Plain keys are silent in fields, dialogs and the seat plan editor. A shortcut only opens something, it never changes a state. | #677 |
| D-SRC-13 | Switching shortcuts off | **A setting, on by default and saved per account** (WCAG 2.1.4). | #677 |
| D-SRC-14 | Where the switch lives | **In the profile settings reached from the operator console,** not on brand profile pages. | #677 |
| D-SRC-15 | When search tries for typos | **A second pass per source, only when the plain pass found nothing and the term has 5 or more characters, on name-like columns only, at `word_similarity` 0.5.** Ids, slugs, numbers and addresses are never fuzzy. Measured on a 100k name corpus: 0.6 loses single-letter typos in long surnames, 0.4 adds unrelated names. | #677, default |
| D-SRC-16 | More `g` letters | **`m` Messages, `g` Game servers, `h` Support requests, `t` Registration types, `p` Galleries, `i` Products, `l` Plan view, `k` Coupons, `v` Venues, `b` Brands, `a` Audit trail, `q` Queues.** The operator chose all of them on 2026-11-06 and put Galleries on `p`, which moved Products to `i`. As before, a person only has the keys of entries they may open. | #726 |
| D-CMP-57 | Organisers creating an entry | **An organiser with `manage-entrants` can create an entry for a person,** solo or as captain of a new team, with the same rules as self-service. It also works after signup has closed, as long as no bracket is drawn. The person is notified. | #680 |
| D-CMP-58 | Editing a later stage | **Allowed until the stage has started:** drawn, closed, or any match, score entry, standing or call to play. The first stage stays under the competition's own form. "How many advance" may change after the stage before has finished, as long as the next stage isn't drawn. | #681, the last part a default |
| D-REG-35 | Who "Who's coming" counts and names | **Live tickets of confirmed registrations: each person once, each unassigned ticket once. Named only if the holder holds a ticket and opted in themselves.** A buyer without a ticket isn't named; crew tickets don't count. Amends ADR-0064. | #682 |
| D-MCP-08 | MCP on production | **Not for now.** Production stays without host, keys or switch; staging and dev keep it. The closed fleet MR !161 holds the certificate and route, if this changes. | #651 |

## Round 29 — 0.42.0: closing the token API's gaps (2026-11-06, operator)

Source: GitLab #689. The scope grew from "the last modules" to as much of the console as a token can safely reach, built in ordered slices (#731 to #746). D-V1-09's account lock and D-V1-11's merge are defaults taken in the run and are open to revision.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-V1-05 | How far 0.42.0 goes | **Close as many gaps as possible, in ordered slices, one release at the end, before the freeze on 2026-11-18.** Cut at the last green develop commit if not everything is green by 2026-11-14. | #689 |
| D-V1-06 | What a token may change | **Seats and door planning, money, roles and rights, community moderation,** each with a capability, an audit entry and `dryRun`. | #689 |
| D-V1-07 | Money | **A limit per token, default 0,** set only by a person in the console. Refunds never land before the limit. | #743, #744 |
| D-V1-08 | Support replies | **Tokens and AI clients may reply to the reporter directly.** | #683 |
| D-V1-09 | MCP is narrower than the API | **API only: money, roles, entries for a person, file uploads, moderation writes.** Account lock and unlock follow moderation, since profile blocking is the weaker action. | #689, #737, #742, default |
| D-V1-10 | Sensitive settings, API only | **Email change with the verified mark; SSO role mappings, only roles the token holds itself; storage settings with a write-only secret.** A token changes the address of, locks or unlocks only an account whose every right it holds. | #741, #742, #747 |
| D-V1-11 | Stays out | **The API and MCP switches, settlement bank details, pairing door devices and the check-in scan, reading secrets back, tokens minting tokens, the tournament desk, Messaging writes.** Account merge isn't built: it needs a person as the actor. | #689, #742, default |
| D-V1-12 | Blocking a profile | **Direct blocking in the console and the API, with a required reason,** without a report behind it. | #737 |
| D-V1-13 | Door planning on closed events | **Stays editable,** in the console and the API. | #684 |
| D-V1-14 | The order import | **Stays open to tokens, protected:** operator-only right, imported accounts and registrations only, API only, every batch audited. | #744 |
| D-V1-15 | Module switches on MCP | **Stay a tool,** marked destructive, like the console they warn and refuse nothing. | #741 |
| D-V1-16 | Telling the old address | **A notice goes to the old address whenever someone else changes it, in 0.42.0,** with the new one masked. | #748 |
| D-V1-17 | Cancelling an unpaid order by token | **Allowed, outside the money limit.** No money moves, though the cancellation voids the unpaid invoice. Audited. | #744 |
| D-V1-18 | Event and FAQ in the token API | **In 0.42.0.** Conclude, cancel and archive are API only and need the event's name in the request, as the console makes a person type it. | #750 |
| D-V1-19 | GameOps sessions and servers in the token API | **In 0.42.0, writes API only.** Passwords are write-only. Connections stay out. | #751 |

## Round 30 — the whole-repo review of v0.41.0 (2026-11-06, operator)

Source: the review of 2026-11-06, issues #690 to #725.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-RV-01 | Trust in Brand Admins | **Everyone with Brand Admin is trusted, no secret rotation for now.** | #691 |
| D-RV-02 | Open registrations per person | **At most 5.** | #693 |
| D-RV-03 | Addresses in the audit trail after an erasure | **Scrubbed.** Reverses Identity spec U10. | #701 |
| D-RV-04 | The hard rules | **Fixed in the 0.42.0 run,** with a CI ratchet against new violations. | #721, #746 |
| D-RV-05 | Develop pipelines | **Every one runs to the end,** so a stack of pushes can't hide a broken commit. | #731 |
| D-RV-06 | Horizon | **Two pods for good,** on staging and production. | #716 |
| D-RV-07 | Rollback rehearsal | **Not done.** The way back stays reverting the pin; the migrations are additive. | #717 |
| D-RV-08 | Load test | **Before the next big sale, in 0.43.0.** | #714 |
| D-RV-09 | Template overrides | **An interpreter instead of Blade, in 0.43.0.** | #745 |
| D-RV-10 | A cart without an account | **A cart keeps needing an account** (ADR-0047, ADR-0080). | default kept |
| D-RV-11 | Focus ring after a shortcut | **Stays, and goes on Esc.** | #726 |
| D-RV-12 | Seat plans on ended events | **No names gate and no organiser switch.** Names follow the event's switch and the person's own setting; unpublish the plan to hide it. | !277 |
| D-RV-13 | Long pages before SX31 | **All of them get split in this run,** the door, money and seat pages included. Those move only what is presentational. | #746 |

## Round 31 — 0.42.3: Plausible and the LAN Party Publishing Standard (2026-11-08, operator)

Source: GitLab #90 and #757. Both ship with the mobile fixes (#756) in 0.42.3.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-ANA-01 | Plausible sites | **One site per brand** on the operator's Plausible instance. A brand stores its site's public script id. Analytics is off unless the instance is switched on (by default only on production) and the brand has an id. | #90 |
| D-ANA-02 | What is measured | **The brand's site, never the console.** URLs go out as route patterns with ids, tokens and references replaced. Goals: event page, ticket selection, seat chosen, checkout started, purchase completed. No user, ticket or order ids. | #90 |
| D-ANA-03 | Where the script comes from | **Relayed through the brand's own host,** script and events, so the CSP stays `'self'`. | #90 |
| D-PUB-01 | How much of LPPS | **The full v2 document, LAN details included,** kept in an optional record per event, not as columns on every event. Reverses the inventory's drop of the LAN fields (EVT-F-013, PUB-F-006). | #757 |
| D-PUB-02 | Which events are listed | **Off per brand until switched on; then every published event unless marked "not listed".** Listing stays separate from publishing. | #757 |
| D-PUB-03 | Release | **Together with the mobile fixes in 0.42.3.** | #756, #90, #757 |

## Round 32 — 0.43.0: game servers, join links and Minecraft (2026-11-08, operator)

Source: GitLab #760. Minecraft servers are not managed by Konventix or Spawnpoint: ops only register them.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-GOP-18 | Which CS2 servers | **Both:** the catalogue's hand-run servers and Spawnpoint's match servers get join links and status. | #760 |
| D-GOP-19 | Who sees join links | **Signed-in holders of a live ticket for the event the server is assigned to.** A match server's play link with password only for that match's players; its TV link for ticket holders. | #760 |
| D-GOP-20 | How status is read | **Konventix queries the servers from the cluster:** A2S for CS2, Server List Ping for Minecraft Java. No agent for status. | #760 |
| D-GOP-21 | Minecraft chat | **A plugin (operator, 2026-11-09):** a small Paper plugin of ours (own repo, `konventix/minecraft-chat`) posts chat lines in batches to a webhook with a token per server and no UUIDs; back into the game over RCON (`tellraw`). No log agent. ADR-0104. | #760 |
| D-GOP-22 | Where server chat shows | **In the room of the competition the server is assigned to, and in the console.** Without a competition, console only. | #760 |
| D-GOP-23 | CS2 chat outside matches | **No.** CS2 chat stays bound to matches (TMT2). | #760 |
| D-GOP-24 | Monitoring | **Live status and a history** (players, outages), no alerting. | #760 |
| D-GOP-25 | When | **All of it before SX31,** in 0.43.0, before the freeze on 2026-11-18. | #760 |
| D-GOP-26 | Client version | **Per game, with an override per server; "latest" is the default and an explicit choice.** Players see a version only when a specific one is set; the console shows it beside the version the server reports and flags a mismatch for Minecraft. | #760 |
| D-GOP-27 | CS2 server chat | **The same chat page as Minecraft:** match chat of matches that ran on a catalogue server, console replies as `say` over RCON; for servers switched to "fun server", chat outside matches through Konventix's own HTTP log address, and such servers are never offered to the tournament desk, so TMT2 never manages them. Changes D-GOP-23. | #760 |

## Round 33 — badges and labels by rule, an uploaded A6 (2026-11-08, operator; 2026-11-09)

Source: GitLab #759, ADR-0105. Amends ADR-0098; D-BDG-14 changes D-BDG-10, D-BDG-15 changes D-BDG-01, D-BDG-20 changes D-BDG-03, D-BDG-21 changes ADR-0098 point 3, D-BDG-27 replaces D-ADM-05. (The issue planned this as Round 32 and ADR-0102; both numbers went to the game server work.)

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-BDG-14 | The A6 | **An uploaded two-page PDF, the same for everybody, no personal data.** One per brand, an event may upload its own. Konventix designs nothing but keeps and hands out the file. | #759 |
| D-BDG-15 | Routes for the A6 | **Download, printer at the entrance, batch print in the console;** chosen per brand, event and ticket type. Holders and buyers can download. The label still comes from the label printer. Print-at-home is allowed for the A6. | #759 |
| D-BDG-16 | Who gets what | **Label yes/no and A6 no/yes with routes,** per brand, overridable per event and per ticket type. Crew is its own group on the brand and the event. Empty inherits. | #759 |
| D-BDG-17 | Without settings | **Everything off until the operator has set the brand.** Built as a switch, see D-BDG-31. | #759 |
| D-BDG-18 | Who sets | **Brand rules: the operator only** (`platform.manage-brands`, like LPPS). **Event and ticket type: brand users with `admission.manage-badge-rules`.** | #759 |
| D-BDG-19 | When a change applies | **The current rule, at printing, showing and downloading,** also for tickets already sold and jobs already waiting. | #759 |
| D-BDG-20 | Label fields | **Per brand, overridable per event; each field always, visitor's choice (default on or off) or never:** username, name, seat, ticket type, social handles, profile QR. | #759 |
| D-BDG-21 | The profile QR | **A field of its own;** it still needs a username. | #759 |
| D-BDG-22 | Crew | **Shows the role always** (D-BDG-09 stays), even when the ticket type field says never. | #759 |
| D-BDG-23 | Fixed fields | **Only the ticket page shows them:** "always" is shown locked, "never" is not shown. No notice before purchase. | #759 |
| D-BDG-24 | The door | **The entrance PWA shows what is handed out after the scan,** without personal data (ADR-0033 stays). | #759 |
| D-BDG-25 | Ledger | **Medium and route** (label, A6 at the entrance, from the console single or batch, downloaded). The first download counts as issued. A reprint is judged per medium. | #759 |
| D-BDG-26 | Staff | **May always print from the console,** label and A6, also against the rules, with a notice and an audit entry. | #759 |
| D-BDG-27 | The old console badge | **Goes** (D-ADM-05: template, renderer, entrance token as QR). The uploaded A6 replaces it; #23 is superseded. | #759 |
| D-BDG-28 | A6 at the entrance | **Generic:** a job has a medium, a station says what it prints. The hardware is open (label-station#9). | #759 |
| D-BDG-29 | Dependency | **`setasign/fpdi` (MIT)** for the TESTSYSTEM mark (#72) and the batch. | #759 |
| D-BDG-30 | When | **Before SX31, together,** in 0.43.x. | #759 |
| D-BDG-31 | Without settings, for now (operator, 2026-11-09) | **As today** (a label for every holder, the ticket page section as before), behind the switch `admission.badges.without_rules` (env `ADMISSION_BADGES_WITHOUT_RULES`: `today`, the default, or `off`, which is D-BDG-17). The operator flips it right after the production deployment. The A6 is off without rules in both modes. | #759 |

## Round 34 — 0.44.0: bot protection (2026-11-11, operator)

Source: GitLab #767, #768, #769, #770, #771. Since 2026-11-09 bots sign up every hour or two (mostly from Tor exit nodes, 33 of 34 accounts never confirmed) and a distributed run guesses passwords at the login; the per-IP limits see neither.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-BOT-01 | Tor and registration | Registration from a Tor exit node is refused with a friendly message; sign-in over Tor stays possible. The exit list is loaded hourly from the Tor Project; a failed load keeps the last list. Switch, on by default. | #768 |
| D-BOT-02 | Honeypot and fill time | The sign-up form carries a hidden field and a signed time stamp; a filled field or a submission faster than a few seconds is refused, no account, no mail. Switch, on by default. | #767 |
| D-BOT-03 | Login limit per account | Besides 5 a minute per address and IP, failed sign-ins are counted per address across all IPs (about 20 an hour, metrics and an alert); beyond that a wrong password is refused at once, the right one always signs in, so nobody can lock an account out. Guessing stays expensive through ALTCHA from the fourth failure (D-BOT-04). | #769 |
| D-BOT-04 | ALTCHA | A self-hosted proof-of-work challenge (ALTCHA, no external service, no cookies), always on sign-up, on sign-in only after 3 failed attempts for the address or the IP; the key is derived from APP_KEY. | #770 |
| D-BOT-05 | Unconfirmed accounts | Accounts not confirmed 7 days after sign-up that hold nothing are deleted through the subject-deletion path; off by default, dry run first, the operator switches it on. | #771 |
| D-BOT-06 | Anubis | No proof-of-work proxy in front of /login and /register for now (in-app Inertia navigation would break on its challenge page); revisit after SX31. | #770 |

## Round 35 — 0.44.1: a game without server control (2026-11-11, operator)

Source: GitLab #772. Some games have no server Konventix can run, start or watch (Minecraft Varo); their matches are played and the result is entered by hand.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-GOP-28 | Manual engine | **A game engine without server control:** games with engine `manual` (e.g. Minecraft Varo) have no match handler; their matches are played without TMT2 and results are entered by hand; the tournament desk offers no server start for them. `cs2` unchanged. | #772 |

## Round 36 — 0.45.0: teams across competitions (2026-11-17, operator)

Source: GitLab #775–#778, from the organizers' run-through of the tournament section on staging (2026-11-13 to 11-15).

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-CMP-59 | Entries that no longer bind a roster | **An entry counts for every roster check only while its competition is not `finished` or `cancelled`.** One shared query for the roster bound, one-team-per-person (D-CMP-48), the join's signup guard, the linked-account rule, interest and the ticket locks; it holds for the code join, the desk's add, fill from the interested list, move and leave. | #775 |
| D-CMP-60 | What the join form says | **Once the code matches a team, the form names the real reason** with the competition's name where there is one (team full, already playing for another team in X, no ticket in your own name, signup of X closed, already on the team); an unknown code gets one short sentence with no details. Supersedes the one-sentence part of design §5.2. The join is throttled per account and a code has 40 bits. | #776 |
| D-CMP-61 | Entering with a team of another team size | **Refused with a hint** when the team holds a live slot (D-CMP-59) in a competition of a different team size: "Dein Team spielt schon in <Turnier> mit Teamgröße 1. Lege für dieses Turnier ein neues Team an." The player page offers a new team beside it; the desk and the token API give the same refusal in their own sentence. The same team size stays allowed. | #777 |
| D-CMP-62 | Incomplete teams at signup close | **No "start anyway" with incomplete teams:** the organizer fills them up or declines them. | #778 |

## Round 37 — 0.45.0: GameOps engine definition and provisioning (2026-11-17, operator)

Source: the read-only GameOps architecture review of v0.44.2 ([review](../reviews/2026-11-17-gameops-architecture/README.md), decisions D1–D8 in its §5) and GitLab #779–#787. Only game modes were real game data: the engine was a two-case label, the match handler's wiring TMT2 and Steam literals in generic code, and every automatic server a Spawnpoint lease. A1–A5 and C1–C4 ship in 0.45.0, before SX31 (2026-11-20).

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-GOP-29 | Server provider (D1) | **SX31 runs CS2 on Spawnpoint.** Afterwards provisioning becomes a setting of the game mode (`none`, `spawnpoint`, `catalogue`), with a provider that claims a free catalogue server. Revisits D-GOP-05. | #783, review §5 D1 |
| D-GOP-30 | Automation gate (D2) | **The engine's capability is the only automation gate;** `DisciplineKind` becomes a label for filters (the gate in `ScheduleMatch` goes). Amends ADR-0024 and ADR-0062. | #780, review §5 D2 |
| D-GOP-31 | Who owns "needs Steam" (D3) | **The engine definition owns it** and the catalogue publishes it; the discipline keeps its own signup rule, prefilled from the engine, with a warning when it is weaker. Not enforced: walk-ins have "Configure anyway". | #780, review §5 D3 |
| D-GOP-32 | Engine per game or per mode (D4) | **One engine per game; provisioning per mode.** A second flavour is a second game or a mode without provisioning. | #779, #783, review §5 D4 |
| D-GOP-33 | Minecraft (D5) | **Stays on `manual` through SX31.** Later an engine without a handler (a server and join address per match) only if a server per match is wanted; a Minecraft match handler only with a concrete tournament format. | #779, review §5 D5 |
| D-GOP-34 | Results by polling (D6) | **Yes:** when the handler reports a finished match, GameOps reads the result through `MatchHandler::result()` and records it like a webhook report, so one lost webhook costs no hand entry. Amends D-GOP-06 ("no getResult"). | #786, review §5 D6 |
| D-GOP-35 | Lead floor at SX31 (D7) | **`GAME_OPS_LEAD_FLOOR_MINUTES=720` on production for SX31,** after the stale `waiting` sessions are abandoned; never 0. An ops step under the freeze, not code. | #787, review §5 D7 |
| D-GOP-36 | Name of the `manual` engine (D8) | **The console names it "Ohne Server, von Hand gespielt" / "Played by hand, no server";** the stored value stays `manual`. Labels come from the server. | #779, review §5 D8 |
| D-GOP-37 | Catalogue provisioning (A5) | **A `catalogue` mode claims a free server of the brand's catalogue inside `AcquireServer`'s transaction,** not through a queued job: the servers the desk picker offers (enabled, the engine's server kind, no fun server, game empty or the match's, RCON password stored), of those only servers assigned to the match's event or to no event, the event's own first, then by name. With none free nothing changes (`ServerPoolBusy`, a 422 for the token API): the session stays `waiting` and the lead tick asks again every minute, oldest match first, which is the queue; the lead floor still ends the wait. A claim is a `catalogue` deployment holding the server (busy tracking and unique index as for a desk pick); the server's secrets are copied onto it and wiped on release. | #783 |
| D-GOP-38 | Retry and a server held as a row (A5) | **Retry keeps a server GameOps holds as a row** (desk-attached or claimed from the catalogue) and sets the match up on it again; only a lease goes back and is asked for again. Review §4.1's rule "Retry is the wrong button on catalogue servers" no longer holds. Without a held server Retry asks the mode's provisioning. | #783, review §4.1 |
| D-GOP-39 | A mode without provisioning (A5) | **`provisioning = none` means no session:** the mode is published as not `automated` and not `reportsResults`, `UpsertMatchSession` retracts or never opens a session, the lead tick skips it, and a mode with open sessions cannot be switched to `none`. Template, TTL and lead are required only for `spawnpoint`; a `catalogue` mode may name its own lead (else `GAME_OPS_DEFAULT_LEAD_MINUTES`, 10); a mode saved with another setting stores no template or TTL. A form or integration that sends no `provisioning` means `spawnpoint` when it names a template, `none` when it does not. Backfill: every mode with a template is `spawnpoint`. | #783 |
| D-GOP-40 | Server commands per mode | **A game mode carries the console commands its matches run on the game server** (`game_ops_game_modes.server_commands`, #806, operator 2026-11-19): CS2 2v2 is real Wingman (`game_type 0`, `game_mode 2`, MR8 with MR3 overtime) and 5v5 names its format instead of resting on TMT2's defaults. One command per entry, no control characters, read when the match is configured. `MatchSpec::$serverCommands`; `Tmt2MatchHandler` sends them as `rconCommands.init` (before the first map loads, where a game mode change takes hold) and `rconCommands.match` (before every map start, after TMT2's own config). No player cap among them: spectators sit above the four players, the roster comes from TMT2 (#805). A stage-level override stays open (TODO "Per-stage map pools or veto schemes").  |

## Round 38 — 0.45.1: Swiss rounds and competition priority (2026-11-17, operator)

Source: GitLab #790, #792 and #793. Chess in the Swiss system runs at SX31 on 2026-11-20, and a Swiss stage only ever paired round one: `PairNextSwissRound` had no caller.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-CMP-63 | Priority between competitions | **Cosmetic for now:** it orders the tournament board and has no effect on call-to-play, person conflicts or servers. Operator 2026-11-17. | #790 |
| D-CMP-64 | Late entry into a Swiss stage | **Configurable per stage:** "late entry until round N" (default off) and "points for missed rounds" (0 or half a point); a late entrant is paired from the next unpaired round. Operator 2026-11-17. Built later. | #793 |
| D-CMP-65 | Who pairs the next Swiss round | **The desk, by hand: "Pair the next round"** on a drawn Swiss stage, with a confirmation, once every match of the round is finished and rounds are left; the same action through the token API (`POST /competition-stages/{stage}:pair-next-round`) and the MCP tool `pair_next_swiss_round`, all under `competition.manage-schedule`. Refused while the round is open, after the last round, before the draw, on any other format and for a competition that is over. **Not automatic:** pairing after the last confirmed result needs a per-stage setting (default off) and a hook in every settle path; left for a later release. | #792 |
| D-CMP-66 | The bye in a Swiss stage | **An odd field sits one entrant out per round, and the bye is a win** (a point on the table, and the virtual opponent in Buchholz). It goes to the lowest-placed entrant who has not had a bye yet, so nobody sits out twice before everybody has. Nothing is stored for it: the standings read it off the draw (a drawn entrant in no match of an existing round). | #792 |
| D-CMP-67 | Rounds of a Swiss stage | **`total_rounds` when set, otherwise `ceil(log2 n)` of the field the stage was drawn from** (the drawn field, not the round-one matches: an odd field's bye is in none). Pairing, the stage's end and the desk read one rule. | #792 |
| D-CMP-68 | What "late entry until round N" means | **N is the last round a latecomer may first play in.** With N = 2 somebody added while round one is on, or between rounds one and two, plays from round two; once round two is paired the door is shut. The round they join is the next one not paired yet, stored on the stage (`entry_rounds`); every round before it is a missed round. N below 2 means off; past the last round nobody joins. Round one is the draw. | #793 |
| D-CMP-69 | Who may join late, and the round count | **The organizer at the desk ("Add an entry", `manage-entrants`), a single player only,** in the first stage of a competition when it is a drawn Swiss stage fed by signup. Player self-service stays closed once the competition runs (signup windows and roster rules are untouched); a team (it enters incomplete) and a later stage (its field is the stage before's table) are refused with the reason. **The round count stays what the stage was drawn for:** latecomers do not add a round (set `total_rounds` to change it). | #793 |
| D-CMP-70 | Scoring a missed round | **0 or half a point per missed round** as the stage says (`missed_round_points`, default 0); it is not a win, not a draw and not a bye. **For Buchholz a missed round is an unplayed round like a bye:** it contributes the entrant's own score as the virtual opponent, so arriving late costs a place in the points and not twice. The exact score (half points) is stored beside the integer points and is what the tables show. | #793 |
| D-CMP-71 | Withdrawn and disqualified entrants in a Swiss stage | **Out of the table and the pairing, never given a bye** (the draw keeps them in `drawn_entrant_ids`, the standings do not read them as sitting out). **Their games still count for the entrants who remain:** a win, a loss or a draw against them stays, and their final score is what their opponents' Buchholz sums. A forfeit is a recorded result like any other. | #793 |
| D-CMP-72 | Draws in a chess stage | **A draw needs both** the discipline (`allow_draws`) **and** the stage (`allow_draws`, off by default for Swiss), and is half a point each. The stage setting had no field in the stage editor; a Swiss stage now has a "A game may end in a draw" checkbox, and the API takes `stageSettings.allow_draws`. | #793 |

## Round 39 — 0.45.2: late entry after the draw, team names per competition (2026-11-18, operator)

Source: GitLab #797 and #798, from the operator's staging test of the Swiss chess competition (brand `demo`, four players, late entry until round 4, no round count).

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-CMP-73 | Late entry before the start | **A drawn Swiss first stage takes a late entry from the draw on, while the competition is still `SignupClosed`,** exactly as a running one does: the person joins `drawn_entrant_ids` from the next unpaired round (round two) with the missed-round points. Without late entry the old rule stays, and the message names both ways: reset the draw, or switch on late entry. **The reason is never silent:** the Entrants page and the desk's Swiss panel show why late entry is closed (off, ended with round N, all rounds paired) in the one sentence `SwissLateEntry::reason()` words, and the stage editor hints, without an error, when "late entry until round" reaches past the stage's round count (D-CMP-67). Resetting the draw forgets the late entrants' rounds. | #797 |
| D-CMP-74 | Where a team name has to be unique | **Within a competition, not within an event** (operator 2026-11-18). A person's 1v1 team carries their handle in every competition of the event, and a team "XYZ" in one competition blocks no other "XYZ" in a third. The index `(brand_id, event_id, name)` is dropped (additive, reversible: `down()` refuses, naming a pair, while two teams of an event share a name). Checked after trimming, collapsing spaces and lowercasing, against every entry of the competition that has not withdrawn, **where a team enters** (`RegistersEntrants`: player signup, the desk's add and, through it, the token API) **and where it is renamed** (every competition the team plays in); the answer is a field error with a free variant ("Griffins-2"). Joining by code, fill-up and move change a roster, never a name, and creating a team checks nothing (it is entered nowhere yet). Two competitions' pages, board and desk resolve teams by id already. **The desk's 1v1 auto-team keeps being a new team named after the handle** rather than reusing the person's solo team of another competition: reuse would reach into rosters, ticket locks and the team-size rule (D-CMP-59..61) for no gain now that the name may repeat. Two teams of one clan in one competition are named apart by the organizer ("Griffins", "Griffins-2"). | #798 |

## Round 40 — 0.45.3: the crew's labels in one go (2026-11-18, operator)

Source: GitLab #801, before SX31 (2026-11-20). Builds on D-BDG-01..31; the operator wants the crew's labels only, printed in advance and stuck on the pre-printed standard badges by the crew.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-BDG-32 | Label batch from the attendee list | **Two buttons next to the A6 ones: "Print labels for this list" and "Print missing labels".** One `reprint` job per ticket at a chosen label station of the event, through the single reprint's rules (`print-badge`, station of the ticket's own event, valid tickets only), in the list's order (name or seat as listed), each label from what the holder chose to show; the station's "print on check-in" switch does not apply. One audit entry `admission.label-batch-requested` (count, station, `only_missing`, `limited`, `against_rule`) instead of one per ticket. | #801 |
| D-BDG-33 | "Missing" | **A ticket of the list with no label in the badge ledger and no label job still open (pending or fetched), whose rules give a label** (the first-label logic's notion). It follows the list's search and filters, unlike the A6 "missing" print, so "filter on crew, print the missing" never reaches visitors. "For this list" is every valid ticket of the list, the staff's own choice, audited when a rule says no (D-BDG-26). | #801 |
| D-BDG-34 | Limit and dialog | **At most 300 per batch, as the A6;** a longer list prints the first 300 and the dialog says so. The dialog names the count (read when it opens, not on every list page), offers the stations that print labels with their online state, says the station must be online and that unprinted jobs expire after 30 minutes, and after queuing links to the label stations page. A station that says it prints A6 only is refused. | #801 |

## Round 41 — 0.45.4: crew seats from the crew list (2026-11-18, operator)

Source: GitLab #803, before SX31 (2026-11-20). Builds on D-CRW-01..11 and ADR-0005: the crew ticket stays an admission with no registration, so a seat comes the way every seat does, from a seating grant of a confirmed registration.

| ID | Decision | Chosen | Status |
|---|---|---|---|
| D-CRW-12 | The crew list gives a seat | **A nullable seat category per crew member** (`crew_members.seat_resource_type_id`), set from a "Crew seat" select per row and a bulk "Give a seat" for the selected rows, none by default. The categories are the event's `unit` categories, read through Platform's `Seating\SeatCategories` (Resources binds it), never Resources' classes. Staffing announces `CrewSeatGranted` (also on a changed category) and `CrewSeatRevoked` (taking it back, removing the person from the crew, or their last shift ending) after commit; every change is audited (`staffing.crew-seat-granted`, `crew-seat-revoked`). No new capability: `staffing.manage-assignments` (D-CRW-08). The token API and MCP get `PUT crew/{member}/seat` and `set_staffing_crew_seat`, and the crew list read carries `seatCategories` and each row's `seatResourceTypeId`. | #803 |
| D-CRW-13 | The system-managed seat type | **Registration ensures one type per event and category, "Crew-Sitzplatz · <category>"**: `invite_only` (never listed, never reachable, no invitation exists for it), free, no price, no quota, no admission grant, one `seating` grant of quantity 1 for that category in `pick` mode. Marked by `registration_types.crew_seat_resource_type_id` (unique per brand, event and category). It takes no part in the sales figures: it does not occupy capacity (`occupiesCapacity()`), the public ticket stats and the console's registration figures leave it and its registrations out. | #803 |
| D-CRW-14 | The seat registration | **A free registration confirmed at once, written the way an import writes history** (`SubmitRegistration`'s guards refuse a type nobody may submit), then `ConfirmRegistration` announces the grants and Resources makes the claim as for any seating grant. It runs inside the import context so no mail goes out (D-CRW-05: nobody is told). The person picks the place in the normal seat picker; the orga places them in the console as ever. A changed category cancels the old registration (its place is released by the ordinary cancel path) and makes a new one; taking the seat back or leaving the crew cancels it. Replays create nothing twice. | #803 |
| D-CRW-15 | Where the rules are | **Staffing decides who has which seat and knows nothing of registrations; Registration keeps the registration and knows nothing of the crew list** (ADR-0004): the two events carry scalars, `CrewSeatGranted` also the category's name. A category that is no seating category of the event (a foreign id, a booth, Resources off for the brand) is refused as a validation error. | #803 |
| D-CRW-16 | The crew ticket shows the crew seat | **A crew ticket offers "Choose a seat" / the place with "Change seat" when its holder has a live crew-seat claim at the event** (#803 follow-up, operator review 2026-11-18). The button leads into the crew-seat registration's own picker (`resources.seating.pick`), the same page "My registrations" reaches; the ticket's per-admission picker stays closed to crew tickets. The claim is found without Resources knowing a registration type: Registration adds `source: 'crew_seat'` to the grants of a crew-seat type and Resources stores it as the additive `resource_claims.source`. The claim is not bound to the crew admission; revoking the seat releases the claim as before and the ticket then shows nothing. | #803 |
| D-CRW-17 | The hub's "My seat" prefers the crew seat | **The live hub's "My seat" leads to the person's crew seat at the event whenever they hold one, whatever ticket they checked in with** (#803, operator's staging review 2026-11-18: a crew member who also held a place in a row ticket reached only the row ticket's picker, which cannot re-pick a single seat). Without a crew seat the link stays the checked-in ticket's own seat. `MyCrewSeatQuery` (by event) beside `MyCrewTicketSeatQuery` (by crew ticket).  |
| D-PLT-26 | Discussion under a page | **A per-page switch "Allow comments and reactions" (`static_pages.comments_enabled`, off by default, additive) gives the page the gallery's whole bundle: like, report and comment thread** (operator 2026-11-18, #802), as the interactions subject type `platform/page`. Visible and writable exactly as the page itself (`PageAccess`: a refusal is a 404; react, comment and report need a signed-in viewer); the mode follows the switch; a draft page is no subject. Editable in the page editor and the token API (`commentsEnabled`; absent keeps the stored value, a new page starts off). "Remove subject" is not offered, unpublishing is the editors' act. | Decided |
| D-PLT-27 | Guest cache and the page's interactions | **The block is built for the real viewer; the guest page cache only ever holds the one built for nobody.** `ServeGuestPageCache` never stores or serves a request with a session or remember cookie (#764), and a page rendered for a signed-in viewer is also marked not-for-cache. A new comment reaches guests when the cached page expires, at most `platform.page_cache.ttl` (60 s) later. | Decided |

## Open

**56 of the 68 inventory decisions remain open.** They are written up in the
inventory documents with context, options, honest costs and a recommendation:

| Area | Open |
|---|---|
| Identity / Compliance / Platform | 12 |
| Commerce / Registration / Admission | 10 |
| Content / Messaging / Community | 10 |
| Event / Resources / Agenda / Staffing | 9 |
| Competition / GameOps | 8 |
| Extensibility / Sponsoring | 7 |

Ask order is by how much each gates: cross-module boundary questions first, then
modelling detail, then post-release modules.

## Committed follow-up work

Two items are now required regardless of what else is decided:

- **CI needs a PostgreSQL service** (ADR-0020). *Update: the local suite now
  runs against Sail's PostgreSQL `testing` database — the remaining work is
  the CI pipeline itself.*
- **`docs/ROADMAP.md` Phase 2 is out of date.** *Done: Phase 1 checklist
  reflects completion, Phase 2 carries the kernel start, ADR-0019 and
  ADR-0024 on Competition.*
