<?php

declare(strict_types=1);

namespace Konventix\GameOps\Chat;

use Konventix\Platform\Observability\Metrics;

/**
 * `game_ops_chat_lines_total{direction, outcome}` and
 * `game_ops_chat_relay_seconds` (spec A4.3). Counted where the decision is
 * taken — a dropped line has no event a metrics listener could hear. Both
 * label sets are closed: `direction` is `in` (game → web) or `out`, the
 * outcome one of the spec's nine and `duplicate` (a Minecraft redelivery, #760). `Metrics` reports a storage failure
 * instead of throwing it, so counting never fails a webhook or a relay.
 */
final class ChatLineMetrics
{
    public const array OUTCOMES = [
        'relayed', 'dropped_team', 'dropped_console', 'dropped_command', 'dropped_empty',
        'dropped_not_live', 'throttled', 'failed', 'skipped_not_live', 'duplicate',
    ];

    public static function count(string $direction, string $outcome): void
    {
        app(Metrics::class)->increment('game_ops_chat_lines_total', [
            'direction' => $direction === 'out' ? 'out' : 'in',
            'outcome' => in_array($outcome, self::OUTCOMES, true) ? $outcome : 'failed',
        ]);
    }

    public static function observeRelay(float $seconds): void
    {
        app(Metrics::class)->observe('game_ops_chat_relay_seconds', $seconds);
    }
}
