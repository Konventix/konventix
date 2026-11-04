# Community — TODO

> Living document. Update it in the same PR that changes the code: check off
> what you completed, add follow-ups you discovered. Do not generate status
> dashboards, percentages, or summary tables here.

**Pulled forward by slice 25.** Community was a Phase 3 module; ADR-0051 and
ADR-0052 brought the profile read models, `u/{username}` and its wall into
release scope. 0.9.0 brought event chat and presence forward too: the
shoutbox (ADR-0067, design `docs/superpowers/specs/2026-09-23-shoutbox-design.md`)
is an event-scoped room with its connection presence and Checked-In badge.
Achievements stay Phase 3 (`docs/ROADMAP.md`), and the backlog below is still a
starting point for that phase.

## Next

- [x] **Connect (0.38.0, #655, D-BDG-04/05)** — request and accept from a profile,
      contact list per event with social handles, in-app notices, GDPR and merge.
      Follow-ups: an explicit unblock (today the blocker lifts a block by asking the
      person), the "met at" event for a connection made before both confirmed, and a
      count badge of open requests on the account menu entry.

- [ ] **A word filter for chat lines** — a later follow-up, not 0.35.0
      (decision log Round 12, D-RES-14 answer): `PostMessage::guardBody()`
      checks length only, and the row tickets' group name ships with a length
      limit and organiser moderation instead; one shared filter for both is
      the follow-up.

- [ ] Slice 26 (galleries) is the next Community work in `docs/ROADMAP.md`;
      groups and clans come after it. Nothing else scheduled.
- [ ] Every room of an event (shoutbox, competition, match) is closed only by
      `EventConcluded` or `EventCancelled` while `community` is on for the
      brand (ADR-0003's listener gate), so a brand that switches the module
      off between opening its rooms and concluding the event keeps those
      rooms open and outside the retention sweep. `docs/operations.md`
      ("Shoutbox") has the manual repair (a tinker line, since
      `event:replay-details --with-state` replays only the current lifecycle
      event and so cannot reach an archived event's conclusion); decide whether the close belongs
      outside the gate, since it builds no read model and only starts a
      retention clock on rows that already exist.
- [ ] A profile link on a room's handle (ADR-0065 point 2). The chat and the
      presence list print `@handle` as plain text because the room's payload
      is one message for every subscriber of the channel, and a link depends
      on the viewer (`OpenableProfiles` / `ProfileLinks`). Options: the client
      asks one batch endpoint for the handles on screen, or the page builds
      links for the lines it renders and the socket's lines stay plain until
      the next catch-up. Decide with the product side whether the link is worth
      a request per page.
- [ ] `authorUserId` still travels on every line (own-line detection in
      `useRoomWall` / `RoomWall`, the report button and the moderators' mute
      target). It is an account id, not a name. A viewer-relative `mine` flag
      cannot ride the broadcast, so replacing it means comparing the handle with
      the viewer's own and fetching the mute target for moderators only.
- [ ] An attendee-list entry stays after a block (Registration's opt-in, not the
      profile) — revisit if moderators ask (#110).
- [ ] Slice 8 (account merge, #285): a `hidden_*` block on the closed account's
      `community_members` row must carry onto the survivor's row for the same
      brand (R8-D4) — a merge must not lift a block. No code until slice 8.

## Backlog (not before Phase 3)

- [ ] Decide how community read models are backfilled when a brand enables the
      feature late.
- [ ] Awards join `CommunityGdprHandler` when that shape exists — personal
      data, and its retention has to be answered together with Compliance.

## Done

- [x] Handles, not real names, in the rooms a participant reads (0.34.0,
      D-CMM-09, #600, ADR-0065), `SPEC.md` "Personal data": the chat panel on
      the competition and match pages, the event room, the hub card and the
      "Wer ist da" list print `@username` (a neutral "Participant" without a
      handle), and `ShoutboxLineData` / `ShoutboxPresenceData` carry no display
      name in the Inertia props, the JSON answers or the Reverb payloads. The
      desk inbox of the console still gets the real name (`WallReader`'s
      `forDesk`), the shoutbox moderation page is unchanged, and the messages
      store no name, so nothing is migrated. This is the Community half that
      the competition fix (D-CMP-50, #598) left open; it belonged to issue #324's
      "Doku / Datenschutz" group, whose list is not edited here — tick it when
      #324 is next triaged.
- [x] Live state for every room (0.21.0 slice 3, #352, part of #324).
      `AnnounceRoomStateChanges` observes `Room` and pushes `room.locked`,
      `room.unlocked`, `room.closed` and `room.reopened`; `MuteChanged` pushes
      `room.mute.changed` to the muted person's user channel; the presence
      heartbeat answers one object (lists, hub visitors, live state), reads
      one `MGET`, is throttled to 6 a minute (`community-presence`), evicts a
      person who lost access with a 404, and `presence.changed` pushes list
      deltas keyed by an opaque `ref`. The event room lists hub visitors as a
      second group; the wall announces only live lines in a dedicated
      `aria-live` region; leaving a room that was never opened no longer
      creates it. `useRoomWall` gained `notice`, `announcements` and
      `applyServerState`.
- [x] #116 desk inbox (0.21.0 slice 5): `RoomWall` desk mode (no room channel, poll
      plus `refreshKey`, inline remove and mute), `DeskRoomPanel`,
      `RoomLockToggle`, and the "Tournament desk" (Turnierleitung) badge on
      staff lines. The wall's presence beat and report button stay participant-only.
- [x] #116 (Community side) competition and match chats (0.21.0 slice 2): rooms, timeline lines,
      page panels, Next games chat link and unread dot. Bridge, live state and
      desk inbox follow in slices 3–5.

- [x] #110 report, block, reset: a moderator resets chosen profile fields
      (`RequestProfileFieldsReset` → `ProfileFieldsResetRequested` → Identity's
      `ResetProfileFields`) and the owner is told in-app (0.21.0 Task 9.3).
- [x] A moderator blocks a reported profile per brand (`HideProfile`, via the
      moderation queue's `subject_removed` on a profile), the owner is told
      in-app, and the console's "Blocked profiles" page lists and unblocks
      (`UnhideProfile`) — `community_members.hidden_*` (0.21.0 Task 9.2, #110).

- [x] Community converted to ADR-0015 (0.21.0 Task 1.2): Actions, Queries
      (room lines, moderation desk, profile page), `RoomAccess`. Its
      per-module architecture test was folded into the app-wide guard in
      0.32.0, which keeps the `community:` actor-name pin (#427).
- [x] Profile walls and shoutbox reports moved onto Platform's interactions
      service (ADR-0076, #409): `ProfileController` embeds the first comment
      page and `Profile.vue` hosts `CommentThread`; reports are filed through
      `interactions.reports.store` and worked in the console's moderation
      queue, the shoutbox desk links to it filtered by the event.
      `ReportMessage`, `ResolveReport`, `CommunityComment`, `CommunityReaction`,
      `MessageReport` and the `community-write` limiter are gone; the sweep and
      `CommunityGdprHandler` purge interactions through `SubjectPurger`. The
      notes below on wall comments, the report triple and the old GDPR order are
      history.
- [x] Shoutbox retention, gating, GDPR and observability (0.9.0 sub-project D
      Task 6, design §7 and §12 items 7-10, ADR-0059, ADR-0067).
      `CloseRoomOnEventClosed` sets `closed_at` from the conclusion or
      cancellation instant (gated, idempotent); `community:sweep-shoutbox` (0.21: `community:sweep-rooms`, per-kind retention, closes every room of the event) runs daily without
      overlapping and deletes a room's messages, reports and mutes 30 days
      later, keeping the room tombstone. `CommunityGdprHandler` exports the
      subject's lines, reports, mutes and admission badges; erasure deletes
      their lines (and the reports on them), anonymises the reports they filed
      (reporter and note), nulls their ULID in every moderator column on
      other rows, and deletes their mutes and badges. Metrics
      `community_messages_posted_total{brand}` and
      `community_shoutbox_broadcasts_total{brand,outcome}`, panels on the
      Platform dashboard, alert `KonventixShoutboxBroadcastFailing` — the
      broadcast moved from the framework's `ShouldRescue` into
      `Listeners\BroadcastToRoom` so a failure is counted, not only reported.
      The report's resolve triple left `$fillable`. `SPEC.md` amended per
      ADR-0067; the chat-transport, retention and presence questions closed.
      `tests/ShoutboxRetentionTest.php`, `tests/ShoutboxActivationTest.php`.
- [x] Capability catalog: `Permission::ModerateCommunity` (shoutbox Task 3),
      held by the desk and granted without admission (D-COM-04).
- [x] First shoutbox migrations (Task 1): brand-owned, ULID keys, rooms
      carrying an event subject (ADR-0067 decision 1).
- [x] Wall comments link the author's `@username` to their profile
      (ADR-0065, bugfix round 2026-09-21 Task 17a) — Wayfinder's
      `community.profile.show`, since this page only exists where the module
      is active; whether the linked page answers is the profile's own
      visibility rule (ADR-0052).
- [x] The wall comment is the handle and nothing else (ADR-0065, D-IDP-15,
      round 4 Task 22): `ProfileController::presentComments()` no longer
      ships `authorName` — `authorsById()` reads the handle column alone —
      and `Profile.vue` renders the linked `@username`, falling back to
      "A member" for an author without one (a tombstoned or not-yet-replayed
      row). The profile heading above keeps display name and handle: that is
      the subject's own page (ADR-0051 §7).
- [x] Write `SPEC.md` — purpose, ownership boundary, event contract.
- [x] `src/Gdpr/CommunityGdprHandler` (slice 25 tail, ADR-0051 §9): exports the
      profile read model, brand memberships, authored comments, reactions and
      event participations; deletes in a fixed order — the subject's own
      reactions first with a recount of the comments they sat on, then the
      comments they authored after the reactions other people left on those,
      then participations, membership and the profile row — so no reaction
      dangles and no `reaction_count` goes stale. No-op both ways for an
      email-only subject: Community holds nothing keyed by a bare address.
      `tests/CommunityGdprTest.php`; Compliance's `GdprSweepTest` runs it in
      the fan-out.
