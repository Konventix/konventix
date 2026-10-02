<?php

declare(strict_types=1);

namespace Konventix\Platform\Metrics;

use Konventix\Platform\Observability\MetricDefinition;
use Konventix\Platform\Observability\MetricKind;

/**
 * Platform's entries in the metric catalogue (ADR-0059). The kernel module
 * owns the observability machinery but had nothing of its own to count
 * until the live hub: `platform_hub_views_total` (D-HUB-04) is recorded by
 * `Hub\HubPage` on every render, not by a listener — a page view is an
 * HTTP fact, and no domain event exists for it. `platform_hub_card_failures_total`
 * (D-HUB-05) is the same shape and the same reason: the shell drops a
 * contribution whose payload threw rather than failing the page, and this
 * counter is the only trace an operator would otherwise have to go looking
 * for in the log. The host's own metrics (requests, queues, health) stay in
 * `ObservabilityServiceProvider`.
 */
final class PlatformMetrics
{
    /** @return list<MetricDefinition> */
    public static function definitions(): array
    {
        return [
            new MetricDefinition('platform_hub_views_total', MetricKind::Counter, 'Live-hub page renders (/live and the home switch).', ['brand']),
            new MetricDefinition('platform_hub_card_failures_total', MetricKind::Counter, 'Live-hub cards and links dropped because the module\'s payload threw (D-HUB-05).', ['brand', 'module']),
            new MetricDefinition('platform_interaction_reports_total', MetricKind::Counter, 'Reports filed on comments and subjects (ADR-0076), by owning module.', ['brand', 'module']),
            new MetricDefinition('platform_interaction_reports_resolved_total', MetricKind::Counter, 'Moderation decisions on reported targets, by module and decision (upheld/dismissed).', ['brand', 'module', 'state']),
        ];
    }
}
