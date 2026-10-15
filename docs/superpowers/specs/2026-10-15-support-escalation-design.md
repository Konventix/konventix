# Support Escalation — design

Date: 2026-10-15 · Issue: #464 · Release: 0.25.0 · Modules: `app-modules/support` (stages, escalation, notices), `app-modules/platform` (`UserDirectory`, `PermissionHolders`, `AuditableEvent` via Compliance) · Builds on: the support design of 2026-09-21 (§7 notices, §9.2 triage holders), ADR-0004 (module boundaries), ADR-0015 (Actions/Queries), ADR-0063 (operator console without a brand)

## 1. Goal

A support request no longer pages every brand admin. It reaches a small first group at once and only climbs to the next group when nobody has reacted within that stage's delay. On sxlan.de one request on 2026-10-14 produced 68 mails to 17 brand admins; after this change the same request reaches one person, and more people only if that person does not react.

## 2. Today (code state 2026-10-15)

- `SupportRequestOpened` → `NotifyOperatorsOnRequestOpened` sends `support.request-notice` (topic `support.requests`, `urgent: true`, In-App + Mail) to **every** triage holder: `support.triage-requests` holders of the filing brand, or `platform.access-admin` holders of the operator for a console filing. The recipient rule is duplicated inline instead of using `Queries\TriageHolders`.
- `SupportRequestMessagePosted` (external message by the reporter) → `NotifyOperatorsOnReporterReply` notifies the same full set again.
- `SupportRequestStateChanged` notifies only the reporter (`NotifyReporterOnStateChanged`), not the orga. The issue's "17 × 4 status changes" count is therefore most likely open + reporter replies; production logs were not readable from this session. The design covers every orga-facing notice, so the count drops either way.
- `TransitionSupportRequest` stamps `seen_at` on the first move out of `received`; opening a request in the console as the first staff member performs that move (`SupportRequestAdminController` ~179).

## 3. Decisions

| ID | Decision |
|---|---|
| D-ESC-01 | **Stages per operator.** One ordered list of stages per operator, no per-brand override. Applies to requests filed on any brand of the operator and on the console. |
| D-ESC-02 | **A stage is a fixed list of people** (account ULIDs), chosen in the console with the `UserDirectory` search (operator reach, `null` brand ids). Names are shown through `UserDirectory::namesFor`; Support never reads Identity tables (ADR-0004). |
| D-ESC-03 | **Delay per stage**, in minutes, counted from the previous stage's notice. Stage 1's delay is 0 (immediate) and not editable. Defaults for new stages: 30 min for stage 2, 240 min for stage 3 and later. Range 5–10 080 (one week). |
| D-ESC-04 | **Night pause per stage** (switch, default on for stages ≥ 2): time between 22:00 and 08:00 in the brand's timezone does not count towards that stage's delay. Same window as Messaging's `HoldPolicy` (`QUIET_START_HOUR`/end); the constants are reused, not copied. Console filings use the application timezone. Stage 1 is never paused (it is the immediate notice). |
| D-ESC-05 | **Reaction stops escalation.** A request has a reaction once any of: `seen_at` is set, `assigned_to_user_id` is set, an orga message (internal or external, author ≠ reporter) exists, or its state is not `received`. Checked at each escalation tick; the first three are already recorded on the request/messages. |
| D-ESC-06 | **Recipients are the reached stages.** Every orga notice about a request (opened, reporter reply) goes to: the assignee if one is set, otherwise everybody notified so far (all reached stages). Nobody outside the reached stages and the assignee receives anything. |
| D-ESC-07 | **Channels unchanged.** Notices keep topic `support.requests` (In-App + Mail, recipient preferences apply) and stay `urgent: true`, so a stage notice is never held in a digest; the night pause (D-ESC-04) already decides *when* a stage fires. |
| D-ESC-08 | **Fallback without stages.** An operator with no configured stages behaves as if it had: stage 1 = the operator's `platform.access-admin` holders (immediate); stage 2 = the filing brand's `support.triage-requests` holders after 240 min with night pause. For a console filing the fallback has stage 1 only. This replaces "everyone at once" for every operator, including dev and staging. |
| D-ESC-09 | **Recipient guard.** At send time a stage member who can no longer see the request (lacks `support.view-requests` on the filing brand, or `platform.access-admin` for a console filing) is skipped and logged in the escalation record as `skipped_no_access`; the stage still counts as reached. The settings page warns about such members per brand. |
| D-ESC-10 | **Once per stage.** A stage is notified at most once per request; a person in two stages is notified once (the earlier stage). Reopening a resolved request does not restart escalation. |
| D-ESC-11 | **Audit and visibility.** Each stage notice dispatches `SupportRequestEscalated` (`AuditableEvent`, action `support.request.escalated`, context: stage position, recipient ids, skipped ids). The request detail page shows the timeline: stage, time, who was notified. |
| D-ESC-12 | **Out of scope:** skipping stages by category or urgency, per-brand stage lists, escalation by other channels (SMS, phone). |

## 4. Data

- `support_escalation_stages`: `id` ULID, `operator_id` ULID, `position` int (1-based, unique per operator), `delay_minutes` int, `pause_at_night` bool, timestamps.
- `support_escalation_stage_members`: `stage_id` (FK cascade), `user_id` ULID scalar (no FK — Identity's table), primary key `(stage_id, user_id)`.
- `support_request_escalations`: `id` ULID, `support_request_id` (FK cascade), `stage_position` int, `notified_user_ids` jsonb, `skipped_user_ids` jsonb, `escalated_at` timestamp; unique `(support_request_id, stage_position)` — the idempotency key for D-ESC-10.
- `support_requests`: add `escalation_stage` smallint default 0 (highest reached position) and `next_escalation_at` timestamp nullable (when the next stage is due; null = nothing pending). Index `(next_escalation_at)` partial where not null.
- The stage list is not snapshotted per request: the request reads the operator's current stages at each tick, so a fix to a stage list helps requests already in flight. `escalation_stage` positions refer to the current list; if the list shrinks below a request's position, nothing further is due.
- Purge: `PurgeSupportRequests` already deletes requests; escalation rows go with them by cascade.

## 5. Flow

1. **Open.** `NotifyOperatorsOnRequestOpened` becomes `EscalateOnRequestOpened`: it calls the Action `EscalateSupportRequest` for stage 1 (immediately, no night pause).
2. **`EscalateSupportRequest::handle(SupportRequest, int $position)`**, in one transaction with the request row locked: return if a row for `(request, position)` exists or a reaction exists (D-ESC-05, except for stage 1); resolve the stage (configured or fallback, D-ESC-08); remove people already notified at an earlier stage; apply the access guard (D-ESC-09); insert the escalation row; set `escalation_stage`; compute `next_escalation_at` for the following stage (D-ESC-03/04) or null; after commit send one `support.request-notice` per recipient (existing `SendMessage` call, unchanged payload) and dispatch `SupportRequestEscalated`.
3. **Tick.** `support:escalate` runs every minute (`withoutOverlapping`, registered in `registerSchedule()`): selects requests with `next_escalation_at <= now()`, state `received`, no reaction; calls the Action with `escalation_stage + 1` as `Actor::system('support escalation')`. A request that gained a reaction gets `next_escalation_at = null`.
4. **Reaction clears the clock.** `TransitionSupportRequest`, `AssignSupportRequest` and `PostSupportMessage` (orga author) set `next_escalation_at = null` in their own transaction, so a request seen at 09:59 does not escalate at 10:00 even if the tick ran late.
5. **Reporter reply.** `NotifyOperatorsOnReporterReply` asks a new Query `SupportNoticeRecipients::for(SupportRequest)` (assignee, else union of `notified_user_ids`) instead of the triage holders.
6. **Due time with night pause.** A pure function `EscalationClock::dueAt(CarbonImmutable $from, int $minutes, bool $pauseAtNight, string $timezone)` adds the delay minutes, skipping 22:00–08:00 local when paused. Unit-tested across midnight, across DST changes (last Sunday of October is during 0.25.0's life), and for delays longer than a day.

## 6. Console

- **Support → Eskalation** (`/admin/support/escalation`, gate `support.manage-escalation` — new operator-only permission, part of the existing operator admin role via `defaultRoles()`; `DeclaresOperatorOnlyCapabilities`).
  - List of stages with position, delay, night pause, members (names via `UserDirectory`), up/down buttons, remove; "Stufe hinzufügen".
  - Member picker: search field over `UserDirectory::search(term, null)`.
  - Warning per member who lacks access on one of the operator's brands (D-ESC-09).
  - Empty list shows the fallback (D-ESC-08) in words.
  - Save replaces the list as a whole (`SaveEscalationStages` Action, like `SyncEventSponsors`), audited.
- **Request detail**: a card "Benachrichtigt" with the escalation rows (stage, time, names, skipped) and, while pending, "nächste Stufe um HH:MM".

## 7. Tests

- `EscalationClockTest` (pure): no pause, pause across 22:00, start inside the night, DST change, multi-day delay.
- `EscalateSupportRequestTest`: stage 1 on open only; stage 2 after delay; stop on seen / assigned / orga reply / state change; once per stage under concurrent ticks; person in two stages notified once; access guard skips and records; fallback stages with and without brand; shrunken stage list.
- `ReporterReplyRecipientsTest`: assignee only; otherwise exactly the notified union; never an unreached stage.
- `EscalationSettingsAdminTest`: gate (403 without permission), save/reorder, member names, access warning, audit row.
- Existing support notice tests updated: a new request no longer reaches every triage holder.
- `support:escalate` command test with `travelTo`.

## 8. Rollout

- Migration adds tables/columns; no backfill. Requests open at deploy time have `next_escalation_at = null` and do not escalate (they already notified everyone).
- After the release: configure stages on production (operator admin first, then "Technik" people, then all brand admins), verify with one test request filed from a test account. This is the precondition for the welcome mail (#158).
