# ADR-0104: Minecraft chat: a plugin posts to a webhook, RCON carries the answers

**Status:** accepted (2026-11-09, operator; decision log Round 32, D-GOP-21 and
D-GOP-22; GitLab #760). Release 0.43.0. Builds on ADR-0004 (module boundaries),
ADR-0012 (GameOps), ADR-0015 (Actions and Queries), ADR-0078 (rooms) and
ADR-0102 (the catalogue with kinds and a competition per server).

## Context

CS2's all-chat reaches a match room through TMT2 and back through TMT2's RCON.
Minecraft servers are run by ops, not by Konventix or Spawnpoint, and nothing
there speaks to Konventix. The operator wants the chat of a Minecraft server in
the chat room of the competition it belongs to and in the console, both ways.
An earlier draft had a log agent beside the server reading `logs/latest.log`; the
operator chose a plugin instead (D-GOP-21).

## Decision

1. **A Paper plugin of ours, in its own repository** (`konventix/minecraft-chat`,
   like the label station). It sends public player chat only (no commands, no
   cancelled messages, no joins, no console), in batches of at most 50 lines and
   16 KB, every second or 20 lines, never on the main thread, with a bounded
   queue. The wire contract is `mc-chat-contract.md` of the run, copied into the
   plugin's README.
2. **A webhook with a token per server.** `POST /api/game-ops/webhooks/minecraft/{server}`,
   `Authorization: Bearer`. The token is generated or rotated in the console,
   shown once, stored as a SHA-256 and compared in constant time; no endpoint
   reveals it, the token API only says whether one is set. A rotation is audited
   (`game-ops.server-chat-token-rotated`, no token). The server's ULID in the URL
   authenticates nothing. Idempotency is per (server, line id) in the existing
   webhook receipts, so a redelivered batch is `202` with `accepted: 0`.
3. **No identity.** The plugin sends the in-game name and no UUID or address; no
   user id is stored anywhere (D-GOP-21). The room shows the name as a game line
   the way an unlinked CS2 player is shown. Linking names to accounts is out of
   scope.
4. **The CS2 chat rules apply.** `ChatLineFilter::acceptText` (empty, `.` and `!`
   commands) and `ChatLineSanitizer` (an allowlist, here 256 characters) run on
   every incoming line before anything is stored or announced.
5. **Two copies, two owners.** The console keeps a copy in
   `game_ops_minecraft_chat_lines` (text encrypted at rest, pruned after 30 days,
   `game-ops.minecraft_chat.retention_days`). When the server has a
   `competition_id`, GameOps announces `MinecraftChatReceived` after commit and
   Community writes a `game` line into that competition's room (ADR-0004: an
   event, no shared table), retained by Community's own rules. Both events that
   carry text are on Telescope's ignore list and never logged.
6. **Back into the game over RCON.** A web line in a competition room reaches
   GameOps as `CompetitionRoomMessagePosted` (the sibling of
   `MatchRoomMessagePosted`, raised by `PostMessage` after commit for web lines
   only, so a game line cannot loop). It is said in every enabled Minecraft server
   assigned to the competition; a desk reply in the console chat view is said in
   that one server. Both are `tellraw @a {"text":"[Konventix] name: text"}`
   (`[Orga]` for the desk), built with `json_encode`, over a small plain Source
   RCON client (`Servers\Rcon`; Minecraft's RCON speaks the same protocol) with
   the port and password of the server's settings. The job
   (`RelayMinecraftChatLine`) is encrypted and unique, retries once, then counts
   and drops, and the per-server budget is the CS2 relay's (1 per 2 s, 20 per
   minute).
7. **The console view.** `admin/game-ops/servers/{server}/chat`: the last 200
   lines newest last, a reply box, the webhook URL, the token controls and the
   last line received; refreshed by a 5 s partial reload while visible. Behind
   `game-ops.manage-servers` and the console scope. Hiding a line blanks it in
   the console copy and is audited by id; the room's copy is moderated in the
   room.

## Consequences

- Konventix opens an outbound TCP connection to a host and RCON port that ops
  entered, as the status probe does for the game port. The RCON password stays
  in the encrypted `secrets`, is only ever sent to the endpoint it was stored
  for (ADR-0102: a moved address clears it) and is never logged.
- Ops must enable RCON in `server.properties` and keep the port reachable from
  the cluster only. RCON is plaintext; that is the protocol's limit.
- The console cannot yet assign a competition (`competition_id` is set through
  the token API); a picker is a follow-up in the module's TODO.
- A server assigned to a competition with no chat room yet gets the room on the
  first line (`RoomResolver::ensure`), refused for a finished competition.
