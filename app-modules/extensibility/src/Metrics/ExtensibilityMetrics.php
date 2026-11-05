<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Metrics;

use Konventix\Platform\Observability\MetricDefinition;
use Konventix\Platform\Observability\MetricKind;

/**
 * Extensibility's entries in the metric catalogue (ADR-0059): the MCP server
 * (ADR-0096). Recorded where the HTTP fact happens (no domain event exists for
 * a refused token or a rate-limited tool call). No alert: a client that cannot
 * connect says so to the person at once. Labels are bounded sets, never a
 * person, client or tool name.
 */
final class ExtensibilityMetrics
{
    /** @return list<MetricDefinition> */
    public static function definitions(): array
    {
        return [
            new MetricDefinition(
                'extensibility_mcp_requests_total',
                MetricKind::Counter,
                'MCP endpoint requests by authentication outcome: authenticated, refused.',
                ['outcome'],
            ),
            new MetricDefinition(
                'extensibility_mcp_tool_calls_total',
                MetricKind::Counter,
                'MCP tool calls by outcome: ok, forbidden, validation_failed, not_found, rate_limited, internal_error, other.',
                ['outcome'],
            ),
            new MetricDefinition(
                'extensibility_mcp_oauth_total',
                MetricKind::Counter,
                'MCP OAuth events: client_registered, registration_cap_evicted (unused registrations dropped to make room: the ceiling is under pressure), code_issued, consent_denied, token_issued, token_refreshed, token_refused, revoked, refresh_replay, code_replay, grant_expired.',
                ['event'],
            ),
        ];
    }

    public static function toolOutcome(string $status): string
    {
        return in_array($status, ['ok', 'forbidden', 'validation_failed', 'not_found', 'rate_limited', 'internal_error'], true) ? $status : 'other';
    }
}
