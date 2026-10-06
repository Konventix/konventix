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
    // A job lost with Valkey or a worker (#422) is pushed again by the
    // reconcile after this long: above the 30/120 s allocation retries and
    // the 5/20/60 s configure backoff, so a healthy retry is never doubled.
    'resume_after_minutes' => (int) env('GAME_OPS_RESUME_AFTER_MINUTES', 10),
    // The lead tick leases no server for a session scheduled longer ago than
    // this (#424): switching the module on late must not lease servers for
    // matches that were due hours ago. The desk can still start them. 0 means
    // no floor.
    'lead_floor_minutes' => (int) env('GAME_OPS_LEAD_FLOOR_MINUTES', 60),
    'renew_below_minutes' => (int) env('GAME_OPS_RENEW_BELOW_MINUTES', 30),
    'acquire_retries' => (int) env('GAME_OPS_ACQUIRE_RETRIES', 2),
    'acquire_retry_delays' => [30, 120],
    'http_timeout' => (int) env('GAME_OPS_HTTP_TIMEOUT', 10),
    'template_cache_seconds' => 600,
    'receipt_retention_days' => 7,
];
