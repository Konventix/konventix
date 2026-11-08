# ADR-0103: Game server status and history, probed from the cluster

**Status:** accepted (2026-11-08, operator; decision log Round 32, D-GOP-20 and
D-GOP-24; GitLab #760 slice 2). Built in 0.43.0. Builds on ADR-0004, ADR-0015,
ADR-0059 and the GameOps module's design (ADR-0012). Shares the server kinds and
catalogue with ADR-0102.

## Context

GameOps knew its servers only as addresses: a catalogue server (a hand-run CS2 box,
since 0.43.0 also a Minecraft server) and a match's Spawnpoint deployment. Nobody
could see whether one answered, how many people were on it, or whether it fell over
during the night. Players need a live status on the event's server page, ops need the
curve and the outages. The operator decided that Konventix asks the servers itself
from the cluster, with no agent (D-GOP-20), and that the product is status and
history only, no alerting (D-GOP-24).

## Decision

1. **Two small protocol clients, plain PHP, no dependency.** CS2 through Source
   A2S_INFO over UDP on the game port, including the challenge a server has sent
   since 2020 (`S2C_CHALLENGE`, asked again with the challenge). Minecraft Java
   through Server List Ping over TCP: handshake, status request, the JSON status, and
   a ping/pong for the latency. Both read name or MOTD, map, version, players online
   and maximum, latency. The Minecraft `players.sample` (names and ids) is never
   decoded, so there is no player name anywhere in the cache, the table or a log.
   Anything a server sends is treated as hostile: bounded buffers (a datagram, 256
   KiB of TCP), a bounds-checked reader, text cleaned to valid UTF-8 without control
   or formatting characters and cut to 120 characters.
2. **One round, one process, one `stream_select`.** `game-ops:poll-status` runs from
   the scheduler every `status.poll_seconds` (30; 10, 15, 20 or 60 are accepted) as
   a sub-minute task. All probes of a round are non-blocking sockets in the same
   loop, each cut off after `probe_timeout` (2 s), the loop after `round_budget` (6
   s). A round lasts as long as the slowest timeout, however many servers are dead: a
   dead server costs its own timeout, never the round. It queues no job on purpose:
   the `game-ops` queue has one or two workers that lease and configure match
   servers, and a status round must never delay a lease.
3. **Who is probed** is decided by `ServerTargets` (ADR-0102): catalogue servers of a
   running or soon starting event and running match deployments. The poll takes the
   list through the `ProbeTargetSource` seam, looks up each target's brand and asks
   the module gate per brand (the scheduler has no brand): a brand with GameOps off is
   not probed.
4. **Current status in the cache, history in a table.** `ServerStatusData` (online,
   players, max players, map, version, name, latency, checked at) per target under
   `game-ops:status:<type>:<id>`, expiring after `status_ttl` (120 s), so lists read
   it without querying a server and a server nobody polls any more reads as unknown,
   never as a stale "online". History is `game_ops_server_samples`: one row per target
   and minute (type, id, brand, minute, online, players, max players, latency), unique
   per (type, id, minute) so a second round in the same minute updates the row. The
   target id is a plain ULID without a foreign key. An outage is a run of
   `online = false`; minutes without a sample mean nobody was polling and are not an
   outage. `PruneServerSamples` forgets rows older than `history_retention_days` (30),
   run by `game-ops:resync` beside the webhook receipts.
5. **Probes must not scan the cluster.** A catalogue host is typed by a brand's staff
   and the probe runs inside the cluster. Loopback, link-local (the metadata address),
   private and reserved addresses are refused as `blocked`, after name resolution,
   unless `status.allow_private` is on. Name lookups are cached (five minutes, one
   minute for a failure) because resolution is the one blocking call left in a round.
   Cluster-internal public-looking ranges cannot be told apart from the outside by an
   address filter; the NetworkPolicy of the chart is the second line.
6. **Console and API.** The history page per catalogue server (`admin.game-ops.servers.history`,
   behind `manage-servers`): status, player curve (the console's `LineChart`), outages
   and the share of sampled minutes the server answered, over 6 hours to 30 days. The
   server list and a match's deployments carry the status as a badge. The token API
   reads the history at `GET /v1/brands/{brand}/servers/{server}/history` and the MCP
   tool `get_game_server_history`; the status rides on the existing server rows.
7. **Metrics (ADR-0059).** `game_ops_probes_total{kind,brand,outcome}` with the
   outcomes online, timeout, refused, invalid and blocked, and
   `game_ops_probe_round_seconds`, so a dead server, a broken route or a firewall
   shows in Grafana without anyone watching the page.

## Consequences

- The cluster must reach the servers: UDP on the CS2 game port (A2S answers on it)
  and TCP on the Minecraft port. A server behind NAT the cluster cannot reach reads
  as offline or timeout, which the probe counter makes visible.
- A2S split packets are not supported (an INFO answer fits in one datagram) and only
  IPv4 hostnames are resolved.
- Samples are per minute and per server: 1,440 rows a day, about 43,000 per server
  over the retention. The prune keeps the table small; no aggregation is stored.
- No alerting: a server going down is visible on the page and in the metrics, and a
  Grafana rule can be added later without touching the module.
