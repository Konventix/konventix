<?php

declare(strict_types=1);

namespace Konventix\Platform\Analytics;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Data\AnalyticsPageData;

/**
 * The shared Inertia prop `analytics` (#90, D-ANA-02, ADR-0101): what the
 * browser needs to report this page and nothing about the person.
 *
 * Null whenever analytics is off, on the operator console (no brand
 * resolves there) and for responses without a matched route. A null prop is
 * also what keeps the tracker tag out of the document.
 */
final class AnalyticsPage
{
    public function __construct(
        private readonly AnalyticsSettings $settings,
        private readonly BrandContext $brand,
        private readonly AnalyticsGoals $goals,
    ) {}

    public function forRequest(Request $request): ?AnalyticsPageData
    {
        if ($this->settings->scriptIdFor($this->brand->current()) === null) {
            return null;
        }

        $route = $request->route();

        if (! $route instanceof Route || ! $request->isMethod('GET')) {
            return null;
        }

        $hasSession = $request->hasSession();

        return new AnalyticsPageData(
            // The route's pattern with its parameters masked: computed from
            // the route, never from the URL the visitor typed.
            path: UrlMasker::mask($route->uri(), $route->getName(), $route->originalParameters()),
            goals: $hasSession ? $this->goals->forRoute($route->getName()) : [],
            events: $hasSession ? $this->goals->pull() : [],
        );
    }
}
