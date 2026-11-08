<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The shared Inertia prop `analytics` (#90, D-ANA-02, ADR-0101): the page's
 * masked path, the goals rendering it counts as, and the one-time events the
 * server queued for this visitor. Null instead of this object when analytics
 * is off for the host.
 */
#[TypeScript]
final class AnalyticsPageData extends Data
{
    /**
     * @param  list<AnalyticsGoalData>  $goals  counted with the page view, once per path
     * @param  list<AnalyticsGoalData>  $events  taken out of the session: reported every time they arrive
     */
    public function __construct(
        /** The route pattern, parameters masked, e.g. `/events/summer-lan`. */
        public readonly string $path,
        public readonly array $goals,
        public readonly array $events,
    ) {}
}
