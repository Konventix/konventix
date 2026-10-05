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
    'renew_below_minutes' => (int) env('GAME_OPS_RENEW_BELOW_MINUTES', 30),
    'acquire_retries' => (int) env('GAME_OPS_ACQUIRE_RETRIES', 2),
    'acquire_retry_delays' => [30, 120],
    'http_timeout' => (int) env('GAME_OPS_HTTP_TIMEOUT', 10),
    'template_cache_seconds' => 600,
    'receipt_retention_days' => 7,
];
