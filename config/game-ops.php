<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| GameOps (design §6, §12)
|--------------------------------------------------------------------------
|
| The tunables of the session lifecycle. Connections (Spawnpoint, TMT2) are
| not here: they are per-brand encrypted rows (D-GOP-07, ADR-0028).
|
*/

return [
    'queue' => 'game-ops',
    'unhealthy_after_minutes' => (int) env('GAME_OPS_UNHEALTHY_AFTER_MINUTES', 10),
    'reclaim_after_minutes' => (int) env('GAME_OPS_RECLAIM_AFTER_MINUTES', 30),
    // The match-room ↔ CS2 chat bridge (0.21.0 spec A4.2): relay budget per
    // session and the longest line said in the server.
    'chat' => [
        'relay_per_2s' => (int) env('GAME_OPS_CHAT_RELAY_PER_2S', 1),
        'relay_per_minute' => (int) env('GAME_OPS_CHAT_RELAY_PER_MINUTE', 20),
        'max_line' => 120,
    ],
    // A fun CS2 server's own chat (D-GOP-27, #760): the address the server
    // posts its HTTP log to, when it is not the app's public URL (inside the
    // cluster the internal ingress); empty means `app.url`.
    'cs2_chat' => [
        'log_base_url' => (string) env('GAME_OPS_CS2_LOG_BASE_URL', ''),
    ],
    // The Minecraft chat relay (#760, D-GOP-21): how long the console keeps
    // its copy of a server's chat.
    'minecraft_chat' => [
        'retention_days' => (int) env('GAME_OPS_MINECRAFT_CHAT_RETENTION_DAYS', 30),
        // Seconds the RCON call may wait for connect and for each answer.
        'rcon_timeout' => (float) env('GAME_OPS_MINECRAFT_RCON_TIMEOUT', 3.0),
    ],
    // A job lost with Valkey or a worker (#422) is pushed again by the
    // reconcile after this long: above the 30/120 s allocation retries and
    // the 5/20/60 s configure backoff, so a healthy retry is never doubled.
    'resume_after_minutes' => (int) env('GAME_OPS_RESUME_AFTER_MINUTES', 10),
    // The lead tick leases no server for a session scheduled longer ago than
    // this (#424): switching the module on late must not lease servers for
    // matches that were due hours ago. The desk can still start them. Only a
    // session not announced since the cutoff is stopped: a late round
    // announced now with its old time is leased (C4). 0 means no floor.
    'lead_floor_minutes' => (int) env('GAME_OPS_LEAD_FLOOR_MINUTES', 60),
    // A session this long past its scheduled time that is still waiting,
    // provisioning or configuring counts as overdue (C4, #787): the gauge
    // `game_ops_sessions_overdue` and KonventixGameOpsSessionsOverdue. A
    // healthy server is live by the match time (the lead is ten minutes).
    'overdue_grace_minutes' => (int) env('GAME_OPS_OVERDUE_GRACE_MINUTES', 5),
    'renew_below_minutes' => (int) env('GAME_OPS_RENEW_BELOW_MINUTES', 30),
    // The lead of a mode that names none (provisioning `none` or `catalogue`,
    // A5 #783): minutes before the match its server is taken. A Spawnpoint
    // mode always names its own.
    'default_lead_minutes' => (int) env('GAME_OPS_DEFAULT_LEAD_MINUTES', 10),
    'acquire_retries' => (int) env('GAME_OPS_ACQUIRE_RETRIES', 2),
    'acquire_retry_delays' => [30, 120],
    'http_timeout' => (int) env('GAME_OPS_HTTP_TIMEOUT', 10),
    'template_cache_seconds' => 600,
    'receipt_retention_days' => 7,
    // Server status and history (#760, D-GOP-20, D-GOP-24). The poll runs from
    // the scheduler every `poll_seconds` (10, 15, 20, 30 or 60); one probe is
    // cut off after `probe_timeout` seconds and the whole round after
    // `round_budget`, so a dead server costs its own timeout, never the round.
    // A current status expires from the cache after `status_ttl` seconds (a
    // server nobody polls any more reads as unknown, not as a stale "online").
    // `allow_cidrs` (comma-separated, IPv4 and IPv6, e.g. `10.99.142.96/27,10.99.142.128/27`) lists
    // the networks the probes may reach although they are private: a LAN's
    // servers sit on private addresses. Loopback, link-local and unspecified
    // addresses stay refused whatever is listed; any other private address is
    // refused (`Status\ProbeAddress`, ADR-0103). `allow_private` is the test
    // suite's switch for its loopback fake servers and is set nowhere else.
    'status' => [
        'poll_seconds' => (int) env('GAME_OPS_STATUS_POLL_SECONDS', 30),
        'probe_timeout' => (float) env('GAME_OPS_STATUS_PROBE_TIMEOUT', 2.0),
        'round_budget' => (float) env('GAME_OPS_STATUS_ROUND_BUDGET', 6.0),
        'status_ttl' => (int) env('GAME_OPS_STATUS_TTL', 120),
        'history_retention_days' => (int) env('GAME_OPS_STATUS_HISTORY_DAYS', 30),
        'allow_cidrs' => (string) env('GAME_OPS_STATUS_ALLOW_CIDRS', ''),
        'allow_private' => false,
    ],
];
