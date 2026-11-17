<?php

declare(strict_types=1);

namespace Konventix\GameOps\Metrics;

use Konventix\Platform\Observability\MetricDefinition;
use Konventix\Platform\Observability\MetricKind;

/**
 * GameOps' entries in the metric catalogue (ADR-0059, spec §12).
 *
 * Counters: `RecordGameOpsMetrics` on this module's own events (servers,
 * failures, results), `RecordProviderCalls` on Laravel's Http client events
 * for requests a GameOps driver marked with `PROVIDER_ATTRIBUTE`, and the
 * webhook middleware. Gauges: `GameOpsGauges` at scrape time.
 */
final class GameOpsMetrics
{
    /** The `Http` request attribute a driver sets so its calls are counted. */
    public const string PROVIDER_ATTRIBUTE = 'game_ops_provider';

    public const string SPAWNPOINT_WEBHOOK_RECEIVED_KEY = 'game-ops:metrics:webhook-received:spawnpoint';

    public const string SPAWNPOINT_WEBHOOK_SEEDED_KEY = 'game-ops:metrics:webhook-seeded-at';

    /** Non-terminal session states the gauge reports, every brand × every state. */
    public const array GAUGE_STATES = ['waiting', 'provisioning', 'configuring', 'live', 'failed'];

    public const array PROVIDERS = ['spawnpoint', 'authentik', 'tmt2'];

    /** The states an overdue session can be stuck in (C4), every brand × every state. */
    public const array OVERDUE_STATES = ['waiting', 'provisioning', 'configuring'];

    /** @return list<MetricDefinition> */
    public static function definitions(): array
    {
        return [
            new MetricDefinition('game_ops_leases_total', MetricKind::Counter, 'Game servers by what became of them: live (a match went live on it), failed (provisioning gave up), expired (its time ran out mid-match), lost (Spawnpoint lost it mid-match), destroyed (a deployment ended, whatever the reason; it overlaps expired and lost).', ['brand', 'outcome']),
            new MetricDefinition('game_ops_provider_calls_total', MetricKind::Counter, 'Calls GameOps made to Spawnpoint, Authentik and TMT2, by outcome: ok, client_error (4xx), server_error (5xx), unreachable (no answer).', ['provider', 'outcome']),
            new MetricDefinition('game_ops_webhooks_total', MetricKind::Counter, 'Spawnpoint, TMT2 and Minecraft chat webhooks by outcome: accepted (2xx), rejected (401/403: bad signature or token), gone (410: the session had ended), invalid (other 4xx), throttled (429), error (5xx).', ['source', 'outcome']),
            new MetricDefinition('game_ops_sessions_failed_total', MetricKind::Counter, 'Match sessions handed to the desk, by reason (spec §6).', ['brand', 'reason']),
            new MetricDefinition('game_ops_results_reported_total', MetricKind::Counter, 'Match results TMT2 reported and GameOps passed to Competition.', ['brand']),
            new MetricDefinition('game_ops_chat_lines_total', MetricKind::Counter, 'Chat lines between a room and a game server (spec A4; a CS2 match room, or a Minecraft server and the competition room of its server, #760), by direction (in: game to web, out: web to game) and outcome: relayed, dropped_team, dropped_console, dropped_command, dropped_empty, dropped_not_live, throttled, failed, skipped_not_live, duplicate.', ['direction', 'outcome']),
            new MetricDefinition('game_ops_chat_relay_seconds', MetricKind::Histogram, 'How long one match-room line took to be said in the server (the TMT2 rcon call).', [], [0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10]),
            new MetricDefinition('game_ops_probes_total', MetricKind::Counter, 'Status probes of game servers (#760) by kind (cs2, minecraft_java), brand and outcome: online, timeout (no answer in time), refused (nothing listens), invalid (not the protocol, or too much), blocked (the host does not resolve or may not be probed).', ['kind', 'brand', 'outcome']),
            new MetricDefinition('game_ops_probe_round_seconds', MetricKind::Histogram, 'How long one status poll round took, all probes together; it should stay near the probe timeout however many servers are dead.', [], [0.05, 0.1, 0.25, 0.5, 1, 2, 3, 5, 8]),
            new MetricDefinition('game_ops_sessions', MetricKind::Gauge, 'Match sessions by state and by where their server came from (spawnpoint, static, manual, none), non-terminal states only, every brand.', ['brand', 'state', 'provisioner']),
            new MetricDefinition('game_ops_sessions_overdue', MetricKind::Gauge, 'Match sessions more than the grace past their scheduled time that are still waiting, provisioning or configuring: the match should be running and has no server (C4). A waiting session counts only while the lead tick would still lease it (not past the lead floor). Every brand and state, zero included.', ['brand', 'state']),
            new MetricDefinition('game_ops_sessions_unhealthy', MetricKind::Gauge, 'Live match sessions TMT2 has not been heard from for longer than the threshold (D-GOP-03).', ['brand']),
            new MetricDefinition('game_ops_webhook_last_received_timestamp_seconds', MetricKind::Gauge, 'When a Spawnpoint webhook last arrived; seeded with the first scrape after deploy. Only on the instance Spawnpoint posts to.', ['source']),
        ];
    }
}
