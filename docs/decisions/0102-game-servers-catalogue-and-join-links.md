# ADR-0102: Game servers: a catalogue with kinds, event assignments and join links built on the server

**Status:** accepted (2026-11-08, operator; decision log Round 32,
D-GOP-18 … D-GOP-25; GitLab #760). Release 0.43.0. Builds on ADR-0004 (module
boundaries), ADR-0012 (GameOps), ADR-0015 (Actions and Queries), ADR-0073 (token
API) and ADR-0085 (`TicketHolding`). The status polling and its history are
ADR-0103; the Minecraft chat (D-GOP-21) is still open.

## Context

GameOps kept a catalogue of hand-run CS2 servers (`game_ops_static_servers`) only
as material for the tournament desk, and leased match servers from Spawnpoint.
Nobody outside the console could see a server, let alone join one. The operator
wants players with a ticket to find every server of their LAN, CS2 and Minecraft,
with a link that joins in one click. Minecraft servers are run by others: ops only
register them.

## Decision

1. **A kind per catalogue server (D-GOP-18).** `ServerKind` (`cs2`,
   `minecraft_java`) on `game_ops_static_servers.kind`, default `cs2` so every
   existing row stays what it was. A Minecraft entry has host, port (25565),
   `rcon_port` (25575) and the RCON password in the existing encrypted `secrets`;
   it has no TV port and no join password, and the save drops both whatever is
   sent. The desk's picker offers, and `AttachManualServer` accepts, CS2 servers
   only. A server a match holds cannot change kind.
2. **Assignment, not ownership.** A server is assigned to any number of events
   through `game_ops_static_server_events` (brand-scoped, the event a plain ULID),
   switched visible with `is_visible`, and optionally tied to one competition
   (`competition_id`, a plain ULID) for the chat of D-GOP-22, which a later slice
   uses. A server without an event is console-only. Saving replaces the event
   list when one is sent and keeps it when none is, so an older API client cannot
   unassign or hide a server; every event must be one of the brand's
   (`ConsoleEventSources`).
3. **GameOps keeps its own event summary.** `game_ops_event_summaries` (slug,
   name, state, timezone, window) is filled from Event's contract events by
   `ProjectEventSummary`, the shape Competition, Agenda and Admission keep, and
   backfilled by `event:replay-details --with-state`. It resolves the player's
   page by slug and tells `ServerTargets` which events are close.
4. **Join links are built on the server (D-GOP-19).** `Servers\JoinLinks`: CS2
   `steam://connect/<host>:<port>/<password>` (the password percent-encoded, left
   out when there is none) and the TV link `steam://connect/<host>:<tv_port>`;
   Minecraft the address `<host>:<port>` to copy, no deep link. The password enters
   a link only for a viewer the caller has judged allowed; it is never built in the
   browser and the RCON password is never read for any of this.
5. **Who sees what (D-GOP-19).** `/events/{slug}/servers` resolves for a published
   or running event. Only a signed-in holder of a live ticket for that event, asked
   through Platform's `TicketHolding`, gets servers (visible, enabled, assigned),
   their join links with the password, and the TV links of the event's running
   match servers. A visitor or a person without a ticket reads that the page needs
   one and receives no server, name or address, not even in the Inertia props.
   Revoking the ticket ends the access on the next request. A match server's play
   link with the password goes only to the players of that match, on the match page
   and the hub's "Next games" card, which already show the connect line to exactly
   those people and now carry the Steam link too. "My tournaments", a frozen page,
   is left alone.
6. **Live status without a reload.** The page refreshes through a JSON feed
   (`game-ops.event.servers.feed`, own budget of 30 a minute) every 15 s, the way
   the hub's cards do; a hidden tab skips its ticks. The status itself is ADR-0103's.
7. **A menu entry only with something to show.** A hub quick link "Game servers"
   asks the same Query as the page and withdraws itself when the event has no
   visible server.
8. **The probe list is a contract.** `Servers\ServerTargets` names what the poller
   probes: enabled catalogue servers of an event that is running or starts within
   24 h, and live Spawnpoint or manual deployments (CS2), each as a `ProbeTarget`
   with no secret. A manual deployment copied from a catalogue server is probed once.
9. **Token API and MCP.** The existing `/v1` server endpoints take and return the
   new fields; passwords stay write-only; MCP stays read-only (D-V1-19).
10. **Client version (D-GOP-26).** A game stores the client version players need
    (null is "latest", the default and an explicit choice). A catalogue server
    overrides it: `client_version_mode` is `game` (the default, and what every
    existing row means), `latest` or `specific`, with the text only for
    `specific`. `Servers\ClientVersion` resolves the effective version for
    every consumer. A Minecraft server may name a game for this. Players see
    "Version x" only for a specific version (catalogue servers, and match servers
    by their game); the console list shows it beside the version the status poll
    reports and flags a Minecraft mismatch. The `/v1` game and server writes take
    and return the fields, audited with the previous value.

## Consequences

- No SteamID or Minecraft UUID is stored. A password never appears in a log, an
  audit entry (which records only whether one is set), the console's Inertia props
  or the page of someone without a ticket; tests search for it.
- A brand that enables GameOps after its events exist needs the event summary
  backfilled once: `event:replay-details --with-state`.
- The competition assignment has no console picker yet: it is set through the API
  and carried through unchanged by the console form. The chat slice adds the picker.
