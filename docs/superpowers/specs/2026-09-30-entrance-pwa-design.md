# Entrance PWA: camera door app, device console, search and undo — design

Date: 2026-09-30. Status: approved in conversation with the operator (2026-09-30), awaiting spec review.
Release: 0.13.0 (milestone 76). Issue: #328, which absorbed #22, #98 and #99 on 2026-09-30.
Inputs: the operator's "Check-in-PWA — Brainstorming-Notizen" and the rulings of 2026-09-25 (comment on #328),
the staffing console (#130, crew badges), brand roles in the console (#163, `admission.entrance-desk`).
Related: ADR-0004 (events are the only coupling), ADR-0018 (door payment is Commerce POS), ADR-0029 (operator
console), ADR-0033 (entrance offline trust model, **amended by this design**), ADR-0045 (default role sets),
ADR-0066 (door checks), ADR-0068 (i18n), the attendee-list design (`2026-09-23-attendee-list-design.md`, #329).

## 1. Problem

`/entrance` is already an installable offline PWA (vite-plugin-pwa, own service worker, IndexedDB, Ed25519
verification in TypeScript, delta feed, idempotent batch sync). Door staff cannot use it at an event:

- no camera — a code arrives only by keyboard wedge or paste;
- no way to create, pair or revoke a device — `EntranceDevice` rows come from factories and the demo seeder only;
  pairing means typing a device token and an event id by hand;
- no check-out in the UI, no undo of a mistaken check-in, no fallback when a code does not scan;
- `flush()` marks every uploaded scan as synced without reading the per-scan server verdict, so a scan the door
  admitted and the server refused disappears silently;
- the device token sits in `localStorage` without expiry;
- checks that apply to everyone (wristband, deposit) can only be declared per registration type;
- nobody can see who operated the device, and there is no check-in log screen.

## 2. Decisions (operator, 2026-09-25 and 2026-09-30)

| # | Decision |
|---|---|
| D-ENT-01 | Pairing is **console-side only**: the console creates a device and shows its token once as a QR; the tablet scans it. No login or pairing from a session on the device. |
| D-ENT-02 | Authentication stays **device-only**. Who operates the device is a **name tag** for audit, chosen from the event's crew list or typed as free text, changed in two steps (tap, confirm). No personal login. *(Amended 2026-11-05, #657: "no PIN" meant no per-person PIN. A shared PIN lock for the door app is added per device, D-LCK-01 … D-LCK-10: the tablet checks it offline, it is a barrier against accidents and casual misuse, and it does not change who operates the device.)* |
| D-ENT-03 | #98/#99 get their UX: camera scan, check-in **and** check-out, undo, manual search as fallback, traffic-light verdict readable from two metres, event-wide checks. |
| D-ENT-04 | **Search is online** (option A): the device asks the server; attendee names appear on screen only and are never stored on the device. Offline, search matches only ticket codes from the device's own scan history. A full offline attendee list (ADR-0033 option B) stays rejected. |
| D-ENT-05 | **Event-wide door checks**: one list per event, each check with a label and a scope, `first_entry` (wristband, deposit) or `every_entry`. Answered like ADR-0066 checks; "not done" is recorded and still admits. |
| D-ENT-06 | **Undo cancels** the check-in (never a check-out): only the device's own most recent accepted check-in, within 5 minutes. Before sync the scan is dropped locally; after sync a cancellation is sent, the row is kept and marked cancelled, presence is recomputed, the delta feed tells the other devices. |
| D-ENT-07 | The console gets an **"Einlass" page per event**, linked from the event dashboard, with tabs Check-in, Devices, Checkpoints, Door checks, Log. |
| D-ENT-08 | The console is the **fallback** for a dead device: its Check-in tab takes a code from a USB scanner or the laptop camera and opens the existing console check-in dialog, online only, on the console checkpoint. The console dialog also asks the event-wide checks. No undo in the console — check-out corrects there, as today. |
| D-ENT-09 | Camera: native `BarcodeDetector` first; the `barcode-detector` package (ZXing-WASM, MIT) is loaded lazily only where the native API is missing (iOS). |
| D-ENT-10 | The crew list for the name tag comes from **Admission's own data**: holders of non-revoked crew admissions (`assignment_id` set) for the event, with display names from `admission_people`. No new cross-module contract. |

## 3. Architecture

Admission owns everything here. The door client stays a standalone Vue app behind the Blade shell
`admission::entrance.client` with its own service worker — not an Inertia page, because the shell must load with
no network. `resources/js/entrance/EntranceApp.vue` (625 lines) is split into screens and libraries:

```
resources/js/entrance/
  EntranceApp.vue            state machine: pairing → name tag → scan; owns the stores
  screens/PairingScreen.vue
  screens/ScanScreen.vue     camera viewport, IN/OUT switch, top bar, last-scan strip
  screens/VerdictOverlay.vue green / yellow / red, checks, undo
  screens/SearchSheet.vue    online search, offline ticket-code search, detail + IN/OUT
  screens/NameTagSheet.vue   crew list, free text, two-step confirm
  screens/RejectedList.vue   "rejected afterwards"
  lib/camera.ts              BarcodeDetector or lazy fallback, torch, pause/resume, de-duplication
  lib/pairing.ts             `#pair=` parsing, token storage, wipe
  lib/queue.ts               scans and cancellations, ordering, per-result handling
  lib/checks.ts              owed checks: ADR-0066 per admission + event-wide with first-entry rule
  lib/{token,evaluate,sync,store,i18n}.ts   existing, extended
```

`lib/camera.ts` is also imported by the console's Check-in tab (§4.1), so both surfaces decode the same way.

Server side: new console controllers and Inertia pages under `app-modules/admission`, new device-API endpoints in
`routes/api/entrance.php` behind `EnsureEntranceDevice`, new actions next to `RecordCheckIn`.

## 4. Console — "Einlass" page `/admin/events/{event}/entrance`

Linked from the event dashboard next to "Teilnehmer", shown when the user holds any capability of the page;
the page opens on the first tab the user may see. All tabs are scoped to the selected brand (#163) and the event.

### 4.1 Check-in (fallback, D-ENT-08) — needs `admission.check-in-attendees`

- A scan field on top: focused text input for a USB/Bluetooth scanner, plus a "Camera" button using
  `lib/camera.ts` with the laptop or phone camera.
- A scanned code is posted to a new console endpoint that verifies the KVX1 token (`VerifyAdmissionToken`) for this
  event and answers with the admission id, or with the refusal reason (wrong event, superseded, invalid). On success
  the existing ticket check-in dialog (`CheckInDialog.vue`) opens for that admission.
- Below: the attendee list's name search (reused component), so a guest without a readable code is found here.
- Writes go through `CheckInFromConsole` on the console checkpoint with `actor_user_id`, exactly as today.

### 4.2 Devices — needs `admission.manage-checkpoints`

- List: label, checkpoint, last seen, status (active / revoked / expired), created by, created at.
- "Add device": label, checkpoint (door checkpoints only, `Checkpoint::doors()`), valid until (default: event end
  plus 12 hours, never before now). If the event has no door checkpoint, one named "Haupteingang" is created with
  the device.
- After saving, a dialog shows the pairing QR **once** and the token as text below it. The QR encodes
  `https://<brand host>/entrance#pair=<token>`; the fragment never reaches a server log. The token is generated
  server-side, only its SHA-256 hash is stored (as today). Closing the dialog loses the token for good.
- "Revoke" with confirmation sets `revoked_at`; the device gets 401 from its next request on.
- Audit entries: device created, device revoked (actor, label, checkpoint).

### 4.3 Checkpoints — needs `admission.manage-checkpoints`

Create and rename door checkpoints. Delete only when the checkpoint has no devices and no check-ins. The console
checkpoint (`kind = console`) is never listed.

### 4.4 Door checks — needs `admission.manage-checkpoints`

The event-wide list (D-ENT-05): label (max 60 chars), scope `first_entry` / `every_entry`, order. At most 10
checks. Stored in `entrance_event_profiles.door_checks`; each check gets a stable key (ULID) at creation so answers
stay attributable when a label changes. Devices pick the list up with their next sync. Unsaved-changes guard per
ADR-0038.

### 4.5 Log — needs `admission.view-check-in-log`

Every `check_ins` row of the event, newest first, paginated: time (event timezone), direction, result and reason,
checkpoint, device or console user, name tag, answered checks, a "cancelled" marker with time and device.
Filters: checkpoint, time range, result (all / rejected only / cancelled only). "Rejected only" is where a scan a
door admitted offline and the server refused shows up. Holder names are shown (console is name-aware per the
ADR-0033 amendment of 2026-09-23).

### 4.6 Console check-in dialog

`CheckInDialog.vue` and `ConsoleCheckInData` gain the event-wide checks next to the ADR-0066 checks. The
`first_entry` scope is resolved server-side: owed when the admission has no accepted, non-cancelled check-in for
the event yet. Answers are stored in `check_ins.conditions_checked` with the check's key and `source: event`.

## 5. Server and device API

### 5.1 Device lifecycle

- `entrance_devices.expires_at` (nullable timestamp). `EnsureEntranceDevice` refuses a device that is revoked or
  past `expires_at` with the same 401 as an unknown token. Legacy rows keep `null` (no expiry); the console always
  sets a date.
- Pairing needs no new endpoint: the tablet stores the token and calls the existing API; the first successful sync
  answers with event, checkpoint and device label (§5.2).
- The client treats **any 401** as revoked: it deletes token, keys, cursor, queue, crew list and scan history from
  IndexedDB and returns to the pairing screen. The token moves from `localStorage` into IndexedDB.

### 5.2 Sync (`GET /api/entrance/delta`) — extended

Additions to the response:

- `event` (`id`, `name`, `timezone`), `checkpoint` (`id`, `name`), `device` (`label`, `expires_at`);
- `door_checks`: the event-wide list (`key`, `label`, `scope`);
- `crew`: `[{user_id, display_name}]` of non-revoked crew admissions for the event (D-ENT-10);
- a new entry kind `check_in_cancelled` (`EntranceDeltaEntry::KIND_CHECK_IN_CANCELLED`): the device removes the
  admission from its checked-in set unless a later `checked_in` entry follows.

### 5.3 Scan upload (`POST /api/entrance/scans`) — extended

- Each scan may carry `operator_user_id` (from the crew list) or `operator_label` (free text, max 60).
- `conditions_checked` may carry event-check answers (`source: event`, check key).
- The client reads `results[]`: `accepted` → synced; `rejected` → moved to the "rejected afterwards" list with
  reason and ticket code; a network error → stays queued.

### 5.4 Cancellation (`POST /api/entrance/cancellations`) — new

Body: batch of `{client_cancel_id, client_scan_id, requested_at, operator_user_id?, operator_label?}`, max 500,
idempotent per `client_cancel_id`. New action `CancelCheckIn`:

- accepts only an **accepted `in`** check-in written by the **same device**, not already cancelled, with
  `requested_at − scanned_at ≤ 5 minutes` (device clock on both sides, so a delayed sync still qualifies);
- sets `cancelled_at`, `cancelled_by_device_id`, the operator fields; the row stays for the audit trail;
- recomputes presence: `LatestAcceptedCheckIn`, `admission_event_presence` and `OwedDoorChecks` ignore cancelled
  rows;
- appends a `check_in_cancelled` delta entry and raises `AdmissionCheckInCancelled` (auditable, metric
  `admission_check_ins_cancelled_total{brand}`);
- answers per item `cancelled` / `refused` with a reason (`not_found`, `other_device`, `too_late`,
  `not_accepted`). A refused cancellation surfaces in the "rejected afterwards" list.

If the scan being cancelled has not reached the server yet when the cancellation arrives (cannot happen with the
client's ordering, §6.6, but is possible with a manipulated client), the cancellation is refused `not_found`.

### 5.5 Search (`GET /api/entrance/search?q=`) — new

- At least 3 characters; matches display name, handle, ticket reference (`XXXX-XXXX`) of admissions of the
  device's event and brand, including crew admissions. At most 10 results.
- Result: admission id, display name, handle, ticket reference, type or role label, state (valid / revoked),
  inside or outside, owed checks (ADR-0066 plus event-wide).
- Rate limit 30 per minute per device (`RateLimiter` keyed by device id), 429 otherwise.
- Each search writes an audit entry: device, name tag, number of results — never the query text.
- Responses carry `Cache-Control: no-store`; the service worker never caches `/api/` (as today).

### 5.6 Check-in and check-out from a search result — new

`POST /api/entrance/admissions/{admission}/check-in` and `/check-out`, body: `conditions_checked`, operator
fields, `client_scan_id`. New action `CheckInFromDevice` calls `RecordCheckIn` with the device and its checkpoint,
like `CheckInFromConsole` does for the console. The admission must belong to the device's event and brand
(404 otherwise). The response is the verdict the device shows. The written row is an ordinary device row, so undo
(§5.4) works for it too.

### 5.7 Schema changes (all additive)

- `entrance_devices.expires_at` timestamp nullable.
- `check_ins.cancelled_at` timestamp nullable, `cancelled_by_device_id` ulid nullable, `operator_user_id` ulid
  nullable, `operator_label` string(60) nullable.
- `entrance_event_profiles.door_checks` json nullable.
- `check_ins.client_cancel_id` string nullable, unique per brand, for idempotency — one scan is cancelled at most
  once, so no separate table.

### 5.8 Permissions and roles

- `ManageCheckpoints` and `ViewCheckInLog` get enforced for the first time (Devices, Checkpoints, Door checks; Log).
- `admission.entrance-desk` gains both; `admission.entrance-staff` keeps `ViewCheckInLog`. `permissions:sync`
  after deploy applies it.
- The console-side token verification for the Check-in tab needs `CheckInAttendees`, like the attendee list.

## 6. The door app

### 6.1 Pairing screen
Shown without a token. "Scan pairing code" opens the camera; alternatively the app reads `#pair=` on start and
removes it with `history.replaceState`. After the first successful sync it shows event, checkpoint and device name
and continues to the name tag.

### 6.2 Name tag
Required once after pairing, then persisted. A label in the top bar; a tap opens a sheet with the crew list, a
filter field and "someone else" (free text); the choice applies only after "confirm". Every scan, search action and
cancellation carries the current name tag.

### 6.3 Scan screen
Camera viewport filling most of the screen (rear camera, `facingMode: environment`), Screen Wake Lock while
visible, camera stopped on `visibilitychange` to hidden. A large IN / OUT switch, default IN, reset to IN after
each OUT scan. Top bar: event, checkpoint, sync state (synced / signature only / offline, with queued count), name
tag, "rejected afterwards" counter. A Search button at the bottom. A hidden focused input keeps USB and Bluetooth
scanners working. After a detection the camera pauses until the verdict closes; the same code within 3 s is
ignored. Torch button when `MediaTrackCapabilities.torch` exists.

### 6.4 Verdict
Full-screen colour, always with icon and word:
- **green "EINLASS" / "AUSGANG"** — closes after 3 s, next scan live;
- **yellow "PRÜFEN"** — checks owed: the admission's ADR-0066 checks and the event-wide checks (a `first_entry`
  check only when the device knows no earlier accepted entry for the admission); each answered confirmed / not
  done; "continue" enables when all are answered, then the scan is recorded;
- **red "KEIN EINLASS"** — reason in large text, dismissed by tap.

Shows the ticket reference, never a name. After an offline scan the device knows no ticket type (token and delta carry ids only), so the type appears only on search results and search check-ins *(amended 2026-09-30 during planning)*. Short beep or vibration on accept, double on refuse; sound
can be switched off (stored on the device). For 5 minutes after an accepted check-in a strip reads
"Last: XXXX-XXXX checked in · Undo".

### 6.5 Search
Online: results as in §5.5; a tap opens a detail with owed checks and IN / OUT buttons; the server's answer shows
as a normal verdict. Offline: a banner "Offline: only ticket codes scanned on this device"; the query matches the
ticket references in the device's scan history, and a hit runs the stored token through the normal offline
evaluation. Search results are never persisted.

### 6.6 Queue and undo
One ordered queue of scans and cancellations in IndexedDB. Undo on a scan still queued removes it locally and
sends nothing. Undo on a synced scan queues a cancellation behind it. `flush()` sends a cancellation after its
own scan and before any later scan: cancellations whose scan was answered in an earlier pass go first, then the
scans, then the cancellations of scans answered in this pass. It handles each result (§5.3, §5.4). Scan history (ticket reference, token, direction, time, result)
is kept for the event and wiped with everything else on 401.

### 6.7 Languages
German and English through the existing `lib/i18n.ts`.

## 7. ADR-0033 amendment (added to its "Amended" block)

> **Amended 2026-09-30 by the entrance PWA design** (`docs/superpowers/specs/2026-09-30-entrance-pwa-design.md`,
> #328). Door staff may see attendee names **on screen**, through an **online** search only; the device stores no
> attendee data and search results are never cached. Scanning stays PII-free: the delta feed, the token and the
> scan history carry opaque ids and ticket references only. The one personal datum a device stores is the display
> name of the event's crew, for the operator name tag; it is wiped on revocation, expiry and any 401. Every search
> is audited (device, name tag, result count). Offline search covers only ticket references from the device's own
> scan history. Option B — a full attendee list on the device — stays rejected for the reasons below.

**Operator to-do (not code):** add the door search and the crew names on door devices to the record of processing
activities and the privacy notice.

## 8. Data and GDPR

- GDPR export: check-ins where the person is the operator (`operator_user_id`) join the existing check-in export.
- Erasure: for rows whose `operator_user_id` is the erased person, both `operator_user_id` and `operator_label` are
  nulled. Free-text labels without a user id are kept (no reliable way to attribute them).
- The crew list reaches only devices of the same event and brand; audit covers searches, device creation and
  revocation, cancellations.

## 9. Testing

Minimal local runs per the project rule; the MR pipeline runs the suite.

- **Pest:** device creation (door checkpoints only, auto-created "Haupteingang", token shown once), expiry and
  revocation → 401; delta response carries event, checkpoint, device, `door_checks`, `crew` (revoked crew badges
  excluded, other events and brands excluded); search scope (event, brand), minimum length, rate limit, audit entry
  without query text; `CheckInFromDevice` through the shared core, 404 for a foreign admission; `CancelCheckIn`
  rules (same device, 5 minutes, accepted `in` only, idempotent) and presence, owed checks and delta after a
  cancellation; event checks owed on first entry only, in the console dialog and the device path; console token
  verification; permissions per tab and the event-dashboard link.
- **Vitest:** decoder choice (native vs fallback), `#pair=` parsing and wipe on 401, queue ordering (scan before
  its cancellation, local drop of an unsynced scan), per-result handling of `results[]`, `first_entry` logic in
  `lib/checks.ts`.
- **Runbook** (`docs/runbook-acceptance.md`, new door section): one Android and one iOS device; pair both by QR;
  scan the rush with WLAN off, re-enable, verify the log; undo before and after sync; search online and offline;
  revoke a device in use and watch it wipe; console Check-in tab with a USB scanner.

## 10. Slices

Each slice is usable on its own and lands on develop in order.

1. **Devices and pairing** — Einlass page with Devices and Checkpoints tabs, dashboard link, `expires_at`,
   pairing by QR / `#pair=`, token in IndexedDB, wipe on 401, sync carries event / checkpoint / device.
2. **Camera and verdict** — `lib/camera.ts`, scan screen, verdict overlay, IN / OUT, per-result handling and the
   "rejected afterwards" list.
3. **Name tag, event checks, console fallback** — crew list in sync, name-tag sheet, operator fields on scans;
   Door checks tab, `door_checks` in sync, owed-check logic on device and in the console dialog; console Check-in
   tab with token verification.
4. **Search** — search endpoint, `CheckInFromDevice`, search sheet online and offline, ADR-0033 amendment.
5. **Undo and log** — cancellation endpoint and action, `check_in_cancelled` delta, presence changes, undo strip,
   Log tab.

## 11. Not in this design

- Door payment / cash register (#360, ADR-0018).
- A full offline attendee list (ADR-0033 option B).
- Personal login or PIN per shift.
- Badge printing at the door.
- Managing dedicated scanner hardware.
- Undo in the console.
