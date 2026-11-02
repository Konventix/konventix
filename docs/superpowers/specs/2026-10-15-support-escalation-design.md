# Support Escalation — design

> **Superseded in part by ADR-0095 (2026-11-02, decision log Round 20, D-NTF-01).** The Support-only model is replaced: notification chains, stages, groups, the clock and the history move to Messaging and serve every module's operator notices. The rules D-ESC-01 … D-ESC-12 below stay valid and keep applying to Support's notices, now run by Messaging's chains. Alerting in VictoriaMetrics is not part of it; D-SUP-10 stays.

Date: 2026-10-15 · Issue: #464 · Release: 0.25.0 · Modules: `app-modules/support` (stages, escalation, notices), `app-modules/platform` (`UserDirectory`, `PermissionHolders`, `AuditableEvent` via Compliance) · Builds on: the support design of 2026-09-21 (§7 notices, §9.2 triage holders), ADR-0004 (module boundaries), ADR-0015 (Actions/Queries), ADR-0063 (operator console without a brand) · Amended 2026-10-17: #494 (stage-1 timing), #495 (roles and groups)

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
| D-ESC-02 | **A stage names people, roles and escalation groups**, in any mix, at least one entry. People are account ULIDs chosen with the `UserDirectory` search (operator reach). A role is a brand-independent key (`default:<default_key>` or `name:<name>`), read through Platform's `RoleHolders` (ADR-0004). An escalation group is a named list of people per operator, edited on the escalation page and reusable across stages. The stage's people are resolved when the stage fires: named people ∪ group members ∪ holders of the roles on the filing brand (every operator brand for a console filing). Names are shown through `UserDirectory::namesFor`; Support never reads Identity or the permission tables. |
| D-ESC-03 | **Delay per stage**, in minutes. Stage 1's delay counts from the request's opening and may be 0 (immediate) up to 10 080; later stages count from the previous stage's notice, 5–10 080. Defaults for new stages: 0 for stage 1, 30 for stage 2, 240 for stage 3 and later. |
| D-ESC-04 | **Night pause per stage** (switch, default on for stages ≥ 2): time between 22:00 and 08:00 in the brand's timezone does not count towards that stage's delay. Same window as Messaging's `HoldPolicy` (`QUIET_START_HOUR`/end); the constants are reused, not copied. Console filings use the application timezone. The switch is off by default for stage 1. A stage 1 with delay 0 and the pause on is sent at once by day and at 08:00 when the request arrives at night. |
| D-ESC-05 | **Reaction stops escalation.** A request has a reaction once any of: `seen_at` is set, `assigned_to_user_id` is set, an orga message (internal or external, author ≠ reporter) exists, or its state is not `received`. Checked at each escalation tick; the first three are already recorded on the request/messages. This applies to stage 1 as well: a delayed stage 1 somebody beat to the request is not sent. |
| D-ESC-06 | **Recipients are the reached stages.** Every orga notice about a request (opened, reporter reply) goes to: the assignee if one is set, otherwise everybody notified so far (all reached stages). Nobody outside the reached stages and the assignee receives anything. While stage 1 is still pending, a reporter reply notifies nobody; stage 1's notice follows when due. With no stage reached and no clock (a request that predates escalation, or one a reaction stopped before stage 1), stage 1's people stand in. |
| D-ESC-07 | **Channels unchanged.** Notices keep topic `support.requests` (In-App + Mail, recipient preferences apply) and stay `urgent: true`, so a stage notice is never held in a digest; the night pause (D-ESC-04) already decides *when* a stage fires. |
| D-ESC-08 | **Fallback without stages.** An operator with no configured stages behaves as if it had: stage 1 = the operator's `platform.access-admin` holders (immediate); stage 2 = the filing brand's `support.triage-requests` holders after 240 min with night pause. For a console filing the fallback has stage 1 only. The fallback's stage 1 stays immediate. This replaces "everyone at once" for every operator, including dev and staging. |
| D-ESC-09 | **Recipient guard.** At send time a stage member who can no longer see the request (lacks `support.view-requests` on the filing brand, or `platform.access-admin` for a console filing) is skipped and logged in the escalation record as `skipped_no_access`; the stage still counts as reached. The settings page warns about such members per brand. The warning covers group members per member, and roles per brand: the role missing on a brand, the role there not granting `support.view-requests`, and 'Console' when a holder cannot open console filings. |
| D-ESC-10 | **Once per stage.** A stage is notified at most once per request; a person in two stages is notified once (the earlier stage). Reopening a resolved request does not restart escalation. |
| D-ESC-11 | **Audit and visibility.** Each stage notice dispatches `SupportRequestEscalated` (`AuditableEvent`, action `support.request.escalated`, context: stage position, recipient ids, skipped ids). The request detail page shows the timeline: stage, time, who was notified. |
| D-ESC-12 | **Out of scope:** skipping stages by category or urgency, per-brand stage lists, escalation by other channels (SMS, phone). |

## 4. Data

- `support_escalation_stages`: `id` ULID, `operator_id` ULID, `position` int (1-based, unique per operator), `delay_minutes` int, `pause_at_night` bool, timestamps.
- `support_escalation_stage_members`: `stage_id` (FK cascade), `user_id` ULID scalar (no FK — Identity's table), primary key `(stage_id, user_id)`.
- `support_request_escalations`: `id` ULID, `support_request_id` (FK cascade), `stage_position` int, `notified_user_ids` jsonb, `skipped_user_ids` jsonb, `escalated_at` timestamp; unique `(support_request_id, stage_position)` — the idempotency key for D-ESC-10.
- `support_escalation_groups`: `id` ULID, `operator_id` ULID (no FK), `name`, timestamps; unique `(operator_id, name)` and a unique index on `(operator_id, lower(name))`, so names are unique per operator regardless of case.
- `support_escalation_group_members`: `group_id` (FK cascade), `user_id` ULID scalar (no FK); primary key `(group_id, user_id)`.
- `support_escalation_stage_groups`: `stage_id` (FK cascade), `group_id` (FK cascade); primary key `(stage_id, group_id)`. Deleting a group removes it from the stages by cascade.
- `support_escalation_stage_roles`: `stage_id` (FK cascade), `role_key` string; primary key `(stage_id, role_key)`. A key that no longer exists on any brand stays stored, resolves to nobody and is flagged on the page.
- `support_requests`: add `escalation_stage` smallint default 0 (highest reached position) and `next_escalation_at` timestamp nullable (when the next stage is due; null = nothing pending). Index `(next_escalation_at)` partial where not null.
- The stage list is not snapshotted per request: the request reads the operator's current stages at each tick, so a fix to a stage list helps requests already in flight. `escalation_stage` positions refer to the current list; if the list shrinks below a request's position, nothing further is due.
- Purge: `PurgeSupportRequests` already deletes requests; escalation rows go with them by cascade.

## 5. Flow

1. **Open.** `EscalateOnRequestOpened` calls `EscalateSupportRequest::opened()`: stage 1 at once when its due time (`EscalationClock::dueAt(created_at, …)`) is not after now, otherwise the clock is armed and the tick runs stage 1. A failed opening arms the retry at the later of stage 1's due time and one minute from now.
2. **`EscalateSupportRequest::handle(SupportRequest, int $position)`**, in one transaction with the request row locked: return if a row for `(request, position)` exists or a reaction exists (D-ESC-05); resolve the stage (configured or fallback, D-ESC-08) and its people (D-ESC-02); remove people already notified at an earlier stage; apply the access guard (D-ESC-09); insert the escalation row; set `escalation_stage`; compute `next_escalation_at` for the following stage (D-ESC-03/04) or null; after commit send one `support.request-notice` per recipient (existing `SendMessage` call, unchanged payload) and dispatch `SupportRequestEscalated`.
3. **Tick.** `support:escalate` runs every minute (`withoutOverlapping`, registered in `registerSchedule()`): selects requests with `next_escalation_at <= now()`, state `received`, no reaction; calls the Action with `escalation_stage + 1` as `Actor::system('support escalation')`. A request that gained a reaction gets `next_escalation_at = null`.
4. **Reaction clears the clock.** `TransitionSupportRequest`, `AssignSupportRequest` and `PostSupportMessage` (orga author) set `next_escalation_at = null` in their own transaction, so a request seen at 09:59 does not escalate at 10:00 even if the tick ran late.
5. **Reporter reply.** `NotifyOperatorsOnReporterReply` asks a new Query `SupportNoticeRecipients::for(SupportRequest)` (assignee, else union of `notified_user_ids`) instead of the triage holders.
6. **Due time with night pause.** A pure function `EscalationClock::dueAt(CarbonImmutable $from, int $minutes, bool $pauseAtNight, string $timezone)` adds the delay minutes, skipping 22:00–08:00 local when paused. Unit-tested across midnight, across DST changes (last Sunday of October is during 0.25.0's life), and for delays longer than a day.

## 6. Console

- **Support → Eskalation** (`/admin/support/escalation`, gate `support.manage-escalation` — new operator-only permission, part of the existing operator admin role via `defaultRoles()`; `DeclaresOperatorOnlyCapabilities`).
  - List of stages with position, delay, night pause (both editable on stage 1 too), people, groups and roles (names via `UserDirectory`), up/down buttons, remove; "Stufe hinzufügen". Roles and groups are added through a select.
  - A groups card: create, rename, delete (with confirm) and members of escalation groups. A group deleted while stages use it leaves them; a stage left empty stays and is warned about.
  - Member picker: search field over `UserDirectory::search(term, null)`.
  - Warning per member and per role who lacks access on one of the operator's brands (D-ESC-09).
  - Empty list shows the fallback (D-ESC-08) in words.
  - Save replaces the list as a whole (`SaveEscalationStages` Action, like `SyncEventSponsors`), audited.
- **Request detail**: a card "Benachrichtigt" with the escalation rows (stage, time, names, skipped) and, while pending, "nächste Stufe um HH:MM".

## 7. Tests

- `EscalationClockTest` (pure): no pause, pause across 22:00, start inside the night, DST change, multi-day delay.
- `EscalateSupportRequestTest`: stage 1 at the opening when due, otherwise from the tick; stage 2 after delay; stop on seen / assigned / orga reply / state change; once per stage under concurrent ticks; person in two stages notified once; access guard skips and records; fallback stages with and without brand; shrunken stage list.
- `ReporterReplyRecipientsTest`: assignee only; otherwise exactly the notified union; never an unreached stage.
- `EscalationSettingsAdminTest`: gate (403 without permission), save/reorder, member names, access warning, audit row.
- `RoleHoldersTest` (Platform) and `EscalationGroupsAdminTest`: role keys and holders per brand; group create, rename, delete, case-insensitive unique names, concurrent delete.
- Existing support notice tests updated: a new request no longer reaches every triage holder.
- `support:escalate` command test with `travelTo`.

## 8. Rollout

- Migrations add tables and columns; no backfill. Requests open at deploy time have `next_escalation_at = null` and do not escalate (they already notified everyone); a request filed before stages were configured is not picked up later.
- After the release: configure stages on production as `docs/operations.md` ("Setting up the escalation after the release") describes (stage 1 at once or after its own delay, then roles and groups), and verify with one test report from a brand host and one from the console. This is the precondition for the welcome mail (#158).
