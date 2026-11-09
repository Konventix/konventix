# Community — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`.

> **Post-release module.** Community is Phase 3 in `docs/ROADMAP.md` —
> deliberately after release scope. Do not start building it earlier. What
> follows is provisional: the ownership boundary is the part worth trusting,
> the rest is marked proposed or left as an open question.

> **Not implemented: achievements (checked 2026-10-25).** Community has shipped
> profiles with walls, event, competition and match rooms, the shoutbox, and
> moderation. It has no achievement catalogue, no awards and no
> `AchievementAwarded` event. Every mention of achievements below is design
> intent that no code backs yet; the design is kept as written.

## Purpose

Community owns the participant community that exists **between** events, not
inside one. It absorbs LanCore's Chat, Presence, and Achievements domains and
gives them a home scoped to the brand rather than to a single event — this
cross-event community is one of the platform's stated differentiators against
pure ticketing tools. A person who attended three of a brand's events has one
community identity, one message history, and one set of achievements across all
of them.

> **Amended by ADR-0067 (2026-09-23).** The event shoutbox is a wall for one
> event, so the sentence above no longer holds as written. ADR-0067 decision 1:
> "**Community is brand-scoped and owns event-scoped rooms within it.** A room
> is first-class and carries a subject — an event now, a match or a
> competition later. The cross-event community identity that the SPEC's
> original sentence was protecting — profile, achievements, membership — is
> unchanged and remains brand-scoped. What changes is that a *room* belongs to
> a subject rather than to the brand at large." The alternative — a second
> module for event-day chat — would have duplicated moderation, profiles and
> the connection signal.

## Owns

- **Community profile** — a per-brand read model of a participant (display name,
  avatar, member since), projected from Identity events. Identity's user stays
  slim (ADR-0004); the community-facing profile lives here.
- **Chat** — rooms per subject (event, competition, match — ADR-0078), their lines (web, game, system), moderation, read markers and retention.
  Every kind is served at `live/rooms/{kind}/{subject}` (`auth`, kind
  `event|competition|match`): `GET …/messages` (`community.rooms.messages`,
  `RoomSnapshotData` without a cursor, the shoutbox feed with `after`/`before`),
  `POST …/messages` (`community.rooms.messages.store`, `throttle:shoutbox-post`),
  `POST …/presence` (`community.rooms.presence`) and `DELETE …/presence`
  (`community.rooms.presence.leave`). The room is created lazily through
  `RoomQuery` only for a reader; every refusal is a 404, and a reader who may
  not write gets the `read_only` refusal (422).
  The console serves a competition or match room to the desk inbox (spec A7.2)
  at `admin/rooms/{kind}/{subject}` (admin host, kind `competition|match`):
  `GET …/lines` (`admin.rooms.lines`, the same JSON as the participant route),
  `POST …/lines` (`admin.rooms.post`, `throttle:room-desk-post`), `POST …/read`
  (`admin.rooms.read`), `DELETE …/lines/{message}` (`admin.rooms.remove`),
  `POST …/mutes/{user}` (`admin.rooms.mute`), `POST` / `DELETE …/lock`
  (`admin.rooms.lock` / `.unlock`). The room comes from `DeskRoomQuery`, which
  asks the subject's module whether this console user moderates it (the
  subject's own staff or `community.moderate-community`) and holds it to the
  console scope: a room of a brand outside the scope or a subject that does not
  exist is 404, a console user who moderates neither is 403. On the console
  `RoomAccess` lets only a moderator read and write.
  Community answers Platform's `RoomActivity` (`Rooms\RoomActivityReader`) for
  Next games and the desk inbox: preview, unread, last author's role and
  "waiting for desk" per subject. It announces every stored line of a
  competition or match room as `RoomActivityPinged` (below), ids only.
- **Presence** — the online/idle signal used in community surfaces. Ephemeral by
  nature.
- **Achievements** (*not implemented, 2026-10-25*) — the per-brand catalog of
  achievements and the awards handed to participants. The facts that trigger an
  award come from other modules' events; the award record is Community's.
- **Community moderation** — mutes, bans, and message removals within the
  surfaces above.

Everything here is brand-owned and uses `BelongsToBrand` (ADR-0010). Being
brand-scoped rather than event-scoped is the point of the module, not an
oversight.

## Does not own

- **User accounts, authentication, profile of record** — Identity. Community
  keeps a read model and never writes back.
- **System and transactional messaging, channel abstraction, delivery log** —
  Messaging. Chat is participant-to-participant; it is not a delivery channel
  and must not be used as one.
- **Articles, announcements, and comments on published content** — Content.
- **Physical presence at the venue: check-in, badges, access rights** —
  Admission. Community presence is an online signal and must never be treated
  as an attendance or access record.

  > **Amended by ADR-0067 (2026-09-23)**, which adds one exception and keeps
  > the prohibition that mattered. ADR-0067 decision 2: "**Community projects
  > an admission badge, and never enforces on it.** The Checked-In state is
  > projected from Admission's public events (`ParticipantAdmitted`,
  > `ParticipantPresenceChanged`) into Community's own read model. It is
  > **displayed** — beside a name, in a presence list — and nothing in
  > Community grants, refuses or gates anything on it." The shoutbox's access
  > gate is Platform's `ActiveEventContext`, which asks Admission's own
  > answer: Community still does not *decide* attendance, it only *shows* what
  > Admission decided. The online/away signal — *connection state* — is never
  > persisted (decision 3). ADR-0054 uses "presence" for an account's presence
  > on a brand, which is unrelated; prefer *connection state* or *admission
  > badge* where the difference matters.
- **Match results and standings** an achievement may be derived from —
  Competition. Community stores the award, not the sporting truth.
- **Shift attendance and staffer records** — Staffing.
- **Who registered for what** — Registration and Admission.
- **Consent, GDPR export and deletion orchestration** — Compliance. Community
  supplies its own `Gdpr/` exporter and honours deletion events.

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
Payloads carry ULIDs and scalars — never Eloquent models.

Community is mostly a consumer. One row is proposed; the rest is undecided.

| Event | Emitted when | Payload |
|---|---|---|
| `AchievementAwarded` (proposed) | A participant earns an achievement | `award_id`, `achievement_id`, `user_id`, `awarded_at` |
| `ProfileHidden` (0.21.0, #110; audited `community.profile.hidden`) | A moderator blocks a profile on one brand | `user_id`, `brand_id`, `hidden_by_user_id`, `hidden_at` |
| `ProfileUnhidden` (0.21.0, #110; audited `community.profile.unhidden`) | The console lifts that block | `user_id`, `brand_id`, `unhidden_by_user_id`, `unhidden_at` |
| `ProfileFieldsResetRequested` (0.21.0, #110; audited `community.profile.fields-reset`, field names only) | A moderator resets parts of a profile; Identity does the reset | `user_id`, `brand_id`, `fields` (⊆ tagline, status_emoji, social_links, avatar, banner), `moderator_user_id` |
| `MatchRoomMessagePosted` (0.21.0, #116, spec A4.2; after commit; **carries message text**, so it is on Telescope's ignore list and no listener logs it) | A web line is posted in a match room (never a game or system line, never another room kind) | `match_id`, `brand_id`, `room_id`, `message_id`, `author_handle` (the ADR-0065 handle), `is_staff` (the subject's `roleOf()` is `staff`), `body` |
| `CompetitionRoomMessagePosted` (0.43.0, #760, D-GOP-22; after commit; **carries message text**, so it is on Telescope's ignore list and no listener logs it) | A web line is posted in a competition room (the sibling of `MatchRoomMessagePosted`; never a game or system line, never an event room) | `competition_id`, `brand_id`, `room_id`, `message_id`, `author_handle`, `is_staff`, `body` |
| `RoomActivityPinged` (0.21.0, #116, spec A7.2; after commit through `PushAfterCommit`, never throws into the post; **no text, no author**) | A line is stored in a competition or match room, whatever its source (web, game, system); never for an event room, never for a redelivery that stores nothing | `room_id`, `brand_id`, `kind` (`competition` or `match`), `subject_id`, `at` |

**Live-state pushes (0.21.0, #352).** Not a contract with other modules — nothing outside Community reacts to them — but the wire names the browser relies on: on the room channel `room.locked`, `room.unlocked`, `room.closed`, `room.reopened` (`RoomStateChanged`, raised by the `Room` observer `AnnounceRoomStateChanges` after the commit; a room is closed while `closed_at` or `subject_closed_at` is set, and the notice is `Rooms\RoomWriteState`'s answer) and `presence.changed`; on the muted person's user channel `room.mute.changed` (`MuteChanged`). None carries message text, a lock reason or an account id; the mute reason is read at send time and goes only to the muted person. A path that changes a room's state must `save()` the model and must not dispatch these itself. A failed send is reported and counted (`community_shoutbox_broadcasts_total{outcome="failed"}`) and never reaches the caller.

### Profile moderation (#110)

Reports on a profile ride Platform's moderation queue (interactions service).
A block is `community_members.hidden_at` / `hidden_by_user_id` / `hidden_reason`:
per person AND brand — the member row of the brand the report was filed on.
`ProjectCommunityMember` never writes those columns, so a replay of Identity's
events cannot unhide. The page answers 404 on that brand for everyone,
including the owner, and stays visible on the person's other brands
(`ProfileAccess::gate()`, hence `ProfileQuery`). The only writers are
`HideProfile` / `UnhideProfile`, both behind `platform.moderate-interactions`;
`UnhideProfile` is additionally limited to the brands of the moderator's
console scope where Community is on (`ModerationReach`). The queue reaches
`HideProfile` through `ProfileSubjectType::removeSubjectInBrand()`, dispatched
as the system actor `community:profile-moderation` (R8-D1; the moderator rides
in the event and the audit entry). The owner gets an in-app notice on the
non-suppressible topic `community.profile-moderated` (template
`community.profile-blocked`); the audit entry records who and when, the reason
stays on the row and in `ReportResolved`. The console lists blocked profiles at
`admin/community/profiles` ("Blocked profiles") and unblocks them there.
A blocked person still counts as a member of the brand for every other check
(`ProfileAccess::viewerIsMember()` reads the row, blocked or not), so they keep
reading and writing walls elsewhere; the block takes away their page, nothing
else (intended). The words are "blocked" / "gesperrt" everywhere the owner or a
moderator reads them (the notice, the profile settings card, the console).

A report on a profile can also end in a field reset (`fields_reset`):
`ProfileSubjectType::resetSubjectFields()` dispatches `RequestProfileFieldsReset`
(same system actor, `platform.moderate-interactions`), which keeps only the
vocabulary fields (tagline, status_emoji, social_links, avatar, banner), emits
`ProfileFieldsResetRequested` after the commit and tells the owner (template
`community.profile-fields-reset`, same topic). Community writes nothing:
Identity resets the columns and images and announces them, so the projection
converges. Username and display name are not resettable.

Scope of a reset: tagline, status emoji and social links are **account-wide**
(columns on Identity's `users`), so a reset clears them on every brand the
person belongs to, not only the brand the report was filed on; avatar and banner
are **per brand** (the membership's images) and only the report's brand loses
them. The owner's notice names only what was actually reset: avatar and banner
are left out when the person has no membership on that brand (and with nothing
else chosen there is no notice). The notice is registered before the event, so
an Identity listener that throws cannot skip it.

### Connect (0.38.0, #655, D-BDG-04/05)

A badge's QR opens the holder's profile `/u/{username}`; a member of the brand
taps **Connect** and the other person answers. Nothing is connected until they
accept (D-BDG-04). There are **no direct messages** (D-BDG-05).

- **Model.** `community_profile_connections` (`Models\ProfileConnection`, brand-owned):
  requester, addressee, nullable `event_id`, `status` (`pending`, `accepted`,
  `declined`, `withdrawn`, `blocked`, `Enums\ConnectStatus`), `blocked_by_user_id`,
  `requested_at`, `responded_at`. One row per **unordered pair and brand** (a unique
  index on `least()`/`greatest()` of the two ids): asking again after a decline or a
  withdrawal moves the same row back to `pending`, so a pair never holds two live
  connections. User columns are plain ULIDs (ADR-0014).
- **Actions** (ADR-0015, `Capability::Authenticated`, row rules in `authorize()`):
  `RequestConnection`, `AcceptConnection` and `DeclineConnection` (addressee),
  `WithdrawConnection` (requester), `RemoveConnection` (either side; deletes the
  row), `BlockConnection` (ignores a person; works without a prior request).
  Reads go through `Queries\ConnectionsQuery` (own rows only, a foreign row is a 404).
- **Who may ask.** A member of the brand who can see the profile under the visibility
  rules (`ProfileAccess::resolveById()`, ADR-0052): an `internal` or `event` profile
  cannot be asked by someone who cannot open it, and the request is always between
  two accounts of the one brand the page is on. A blocked requester and a person
  declined less than 30 days ago (`RequestConnection::DECLINE_COOLDOWN_DAYS`) get the
  same quiet "not possible right now"; a block is not announced. The decline cooldown
  has its own clock (`declined_at`), so blocking the row and asking again does not skip
  it. A block by the other person is never taken over: blocking a row the other side
  blocked does nothing and says nothing. If the other person already asked you, asking
  back accepts at once; two requests at the same moment end the same way (the loser of
  the unique index runs once more and accepts).
- **Notice limit.** At most one "wants to connect" notice per pair and direction in
  24 hours (`RequestConnection::NOTICE_WINDOW_SECONDS`, a `Cache::add` key), so
  withdrawing and asking again does not ring the other person's bell again. Withdrawn
  itself has no cooldown.
- **Rate limit.** 30 new requests per person and brand in a rolling day
  (`RequestConnection::MAX_PER_DAY`, a `RateLimiter` key, counted when a request is
  stored) plus the route throttle `community-connect` (20 writes a minute per account).
- **Contact event.** When a connection is accepted the event is stored
  (`Connections\ContactEvent`): of the events where **both** hold a confirmed
  participation (`community_event_participations`), an ongoing one (not closed, `now`
  inside its window), else the one that starts last, else `null`. For this
  `community_event_summaries` gained `name`, `starts_at`, `ends_at`, projected from
  `EventCreated` / `EventRescheduled` (backfilled from `events` in the migration).
- **What it unlocks.** "My contacts" (`/my/contacts`, `community.contacts.index`,
  account menu): accepted contacts grouped by event ("met at SX31", newest first, the
  group without an event last) with a profile link and the contact's **social handles,
  read straight from their profile whatever its visibility** (only the handles; the rest
  of a hidden profile stays hidden, and a moderator-blocked profile is left out). A
  contact's username, name and avatar always show; their tagline, and the name and
  avatar of a pending request, only where `ProfileAccess` lets the viewer open that
  profile (otherwise the username stands in for the name).
  Removing or blocking ends it for both sides. The same page lists requests waiting for
  an answer, incoming (accept, decline, block) and outgoing (withdraw).
- **Profile button.** `ProfileController` passes `connect` (`guest`, `none`, `pending`,
  `incoming`, `connected`, `blocked`; null on one's own page and for a non-member). A
  signed-out viewer's button is a link to `GET /u/{username}/connect`, behind `auth`:
  the login stores it as the intended URL and the GET redirects back to the profile
  (never a write on a GET). Writes: `POST /u/{username}/connect` and
  `/my/contacts/{connection}/accept|decline|block`, `DELETE .../request` (withdraw) and
  `DELETE /my/contacts/{connection}`.
  The row-bound URLs (`acceptUrl`, `declineUrl` for `incoming`, `withdrawUrl` for `pending`)
  are present only in the state where that viewer may act; a blocked viewer reads `none`
  with no row URL.
- **Notices** (Messaging, ADR-0041/0048, the module owns its messages): templates
  `community.connect-requested` ("X wants to connect", links to the contacts page to
  accept or decline) and `community.connect-accepted`, under the topics
  `community.connect-request` and `community.connect-accepted`. **In-app by default;
  mail is an opt-in channel** the person can switch on in their preferences (both topics
  are suppressible), the conservative choice for a notice a stranger can trigger. The
  person appears as `@username` (ADR-0065). Declining, withdrawing, removing and blocking
  send nothing.
- **Personal data.** Export: `connections` (role, state, event, times, the other
  person's handle; never their social handles). Erasure deletes every row the person
  is part of, on both sides. Account merge moves rows to the survivor; a pair between
  the two merging accounts is dropped, and where the survivor already has a row with
  the same third person the stronger stays (blocked over accepted over pending over
  declined over withdrawn).

## Consumes

Events from other modules that this module listens to, and the read models it
maintains from them.

All rows below are **proposed**. Listeners must be idempotent and replayable
(ADR-0004) and must short-circuit when the feature is off for the brand
(ADR-0003).

| Event | Owning module | Why |
|---|---|---|
| User profile events (proposed) | Identity | Build and maintain the community profile read model |
| Check-in events (proposed) | Admission | Attendance-based achievements |
| Match and result events (proposed) | Competition | Competition-based achievements |
| Registration confirmation events (proposed) | Registration | Establish community membership for a brand's participants |
| EventConcluded, EventCancelled | Event | close every room of the event (retention clock) |
| MatchHistoryRecorded (0.21.0) | Competition | write one system line into the match room, idempotent on the entry (`RecordMatchTimeline`) |
| GameChatReceived | GameOps | gated on `community`; `Listeners\RecordGameChatLine` ensures the match room and dispatches `RecordGameLine` as `community:game-chat`, deduplicated on sha256(session \| saidAt \| text); refused on a closed room |
| MinecraftChatReceived (0.43.0, #760) | GameOps | gated on `community`; `Listeners\RecordMinecraftChatLine` ensures the competition room and dispatches `RecordGameLine` as `community:game-chat` with the in-game name as the label (no account), deduplicated on sha256(server \| line id); refused on a closed room |
| MatchScheduled | Competition | ensure the match room exists and clear its `subject_closed_at` (`FollowMatchRoomState`) |
| MatchFinished, MatchCancelled; CompetitionFinished, CompetitionCancelled | Competition | set `subject_closed_at` on an existing match or competition room — display and broadcast state; `canWrite()` of the subject refuses lines, `closed_at` stays the event's retention clock |
| AccountsMerged (#285) | Identity | ungated; `Listeners\MoveCommunityDataOnAccountsMerged` moves participations, presence, mutes, member rows, chat lines and read markers to the surviving account inside the merge transaction (survivor's row wins per event / brand / room, the newer read marker wins, both mutes of a room are kept, a profile block on the closed member row carries onto the survivor's when it has none). The closed profile row is deleted with its wall, so `/u/{old}` answers 404. Moderator columns stay, authorless system and game lines stay. The listener writes this module's primary tables directly (design spec Part D4: a merge listener is a data move inside the merge transaction, not a domain action) |

## Personal data

**Handles, never real names, in a room a participant reads** (0.34.0,
D-CMM-09, #600, ADR-0065). A room names a person as `@username` and nothing
else: `ShoutboxLineData::$authorUsername` on every line and
`ShoutboxPresenceData::$username` on every presence row, wherever they travel
— the event room's Inertia props, the hub card, the snapshot and feed JSON of
every room kind (competition and match panels included), the author's own post
answer, the heartbeat, and the Reverb payloads `shoutbox.message.posted` (web,
game and system lines) and `presence.changed`. The real name is not in any of
them at all, because a name in the JSON of a page is the name on the page
(ADR-0065 point 4). The handle is read from `community_profiles.username`, this
module's own read model (`CommunityProfile::usernamesFor()`, ADR-0004); an
account Community has no row for is a null `username`, and the client prints
the neutral "Participant" (`rooms/handle.ts`) — never the name, the e-mail or
the ULID.

The display name is read on one path only. `WallReader` takes `forDesk`
(default false), and only `RoomDeskController` — the operator console's desk
inbox, `admin/rooms/{kind}/{subject}` — passes true, which adds the `Optional`
keys `authorDisplayName` / `displayName` beside the handle (ADR-0029: real
names on the console, where a moderator has to know whom they mute). A
participant's JSON therefore has no such key. The desk wall does not subscribe
to the room channel, so no broadcast carries a name either. The shoutbox
moderation page (`ModerationDesk`) and "Blocked profiles" are the console's and
unchanged, and a profile page keeps its own shape (ADR-0065 point 1).

A line stores only `author_user_id` — plus `author_label`, the in-game name of a
game player with no linked account, which is not an account's name — so the
handle is resolved when the line is read: a rename shows on the next read, and
no name sits in a message row to be migrated, tombstoned or forgotten.
Erasure deletes the person's profile row and their lines
(`CommunityGdprHandler`), so no stale handle is left to print.

Deliberately not in this change: a profile link on a room's handle (the
broadcast is one payload for every subscriber and a link depends on the viewer
— `OpenableProfiles` — so a link would be present on the page and missing on
the socket) and `authorUserId` on a line (own-line detection and the
moderators' mute target need it; it is an account id, not a name, and ADR-0064
§3 keeps it off presence rows). Both are in `TODO.md`.

## Dashboard

`community.activity` (community zone, `CommunityActivityQuery`, capability `community.moderate-community`): posts per bucket and brand with their active members (lines typed on the web only — match-timeline system lines and game-server lines are automated and not counted), on Platform's shared count-trend card.

## Capabilities

Declared in `src/Enums/Permission.php`. Roles that grant them are per-brand
data, not code (ADR-0013).

Not yet defined. The catalog will need at least a moderation dimension
(removing messages, muting and banning participants) distinct from ordinary
participation, plus an administrative dimension for managing the achievement
catalog. The final list is decided when the module is built.

Community is dispatcher-only (ADR-0015, spec 0.21.0 D1): every Action is an
`AuthorizingAction`, controllers dispatch and run `Queries\*`. Participant
operations declare `platform.authenticated` and carry the room rule in
`authorize()`/`for()` (`Rooms\RoomAccess`); a participant denial is a 404. The
profile page reads through `Queries\ProfileQuery` (a guest as
`Actor::system('community:public')`, `ProfileAccess`'s rule unchanged).
Moderator verbs declare `platform.authenticated` too and authorize through
`RoomAccess::mayModerate()`, so a subject's own staff can moderate the rooms
its module grants.

## Activation

Pennant feature: **`community`**. Registration happens at boot regardless; the
feature gates routes, navigation, UI slots, and listeners (ADR-0003).
Contributes `community/ProfileLinkCard` to Identity's `settings.profile` slot: the
link to the person's own profile and, when a moderator blocked it on this
brand, the notice with the reason (#110).

With the feature off, a brand has no chat, no presence indicators, and no
achievements — routes and navigation entries disappear and the listeners
short-circuit, so no community read models are built for that brand at all.
That last part matters: enabling the feature later leaves a brand with an empty
community history unless the projections are backfilled (see open questions).

## Rate limits

Four named limiters, configured in
`CommunityServiceProvider::configureRateLimiting()` and keyed on the account
with the IP as the fallback:

- `shoutbox-post` — the event shoutbox's coarse half of D-COM-09's budget
  (5 messages / 10 seconds per person; the per-room half lives in
  `PostMessage`).
- `room-desk-post` — the console's desk posts into match and competition
  rooms: 120 per minute per account across rooms (a desk answering into many
  rooms must not share the participants' 5 / 10 seconds; `PostMessage`'s
  per-room half still applies).
- `community-connect` — Connect's writes, 20 per minute per account; the real budget
  (30 new requests a day) is `RequestConnection`'s (#655).
- `community-presence` — the presence heartbeat, 6 per minute per account
  (`RoomPresence::MAX_BEATS_PER_MINUTE`); the page beats once a minute and
  again when its tab is hidden or shown, and a 429 is ignored by the client.

The profile wall and shoutbox reports run on Platform's interactions
service (ADR-0076) and carry its limiters (`interactions-comment`,
`interactions-report`); `community-write` went with the old wall endpoints.

## Open questions

- Backfill: when a brand enables Community late, are read models rebuilt by
  replaying events, by a one-off import, or not at all?
- ~~Chat transport~~ — closed by ADR-0021/ADR-0025 (Reverb, one application
  per brand), as ADR-0067's consequences note; the shoutbox broadcasts on a
  private per-room channel.
- A dropped socket freezing the wall (#340) — the client
  (`useRoomWall.ts`, formerly `useShoutboxWall.ts`) no longer waits on the channel forever: a
  `pusher:subscription_error`, ten seconds with no `subscribed`, or no
  Reverb key on the page at all each flip its `pushState` to `down` and
  start polling for new lines every 15 seconds while the tab is visible, and
  the wall shows a muted line saying so. `subscribed` firing later — the
  first subscription or any reconnect — flips it back and stops the poll.
  The actual #340 root cause was the key read itself
  (`resources/js/lib/reverbKey.ts`): it read the Reverb key from
  `#app[data-page]`, but Inertia v3 puts the payload in `<script
  data-page>`, so every page ran keyless until that read was fixed. This
  does not cover every drop, though: a socket that goes away *after*
  subscribing fires no channel event, so `pushState` stays `up` and the
  wall goes quiet with no status line until pusher's own reconnect
  resubscribes it — that catch-up, not a detected drop, is what ends the
  freeze, and it is pre-existing behaviour this round did not change.
  `BroadcastToRoom` logs a `Shoutbox broadcast failed` warning beside its
  `outcome=failed` metric, so the server side of an outage shows up without
  a metric query.
- ~~Moderation obligations and retention~~ — settled for the shoutbox by
  D-COM-05: messages, mutes and their reports are deleted 30 days after
  `EventConcluded`, the room row stays as a tombstone, and GDPR export and
  erasure apply regardless (`CommunityGdprHandler`, design §7).
- Achievement rules: declarative definitions evaluated against incoming events,
  or code per achievement inside the module.
- ~~Whether presence is persisted at all~~ — ADR-0067 decision 3: connection
  state lives in Redis with a TTL and is never persisted; the admission badge
  is the only durable half.
- Whether the personal agenda (bookmarked programme items) belongs here or to
  Agenda.
- Who "Wer ist da" may list (#324). Since the 0.9.0 final review it lists only
  the people present in the room, with their Checked-In badge, because a list
  of everyone the door scanned in is an attendee roster that ADR-0064 makes
  opt-in. Whether absent attendees who opted in may appear, by username, is the
  operator's call (design §14).
  Since 0.21.0 the event room also lists people on the hub page as a second
  group, "on the hub", under the same rule: only accounts that may read the
  room, and only while they heartbeat; competition and match rooms list none.
