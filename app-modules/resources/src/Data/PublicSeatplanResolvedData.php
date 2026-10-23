<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Models\Plan;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Server-resolved props for the `public-seatplan` block's Vue component
 * (D-RES-07). Small on purpose: the plan has up to ~2000 elements and the
 * block is rendered into every guest page, so geometry and occupancy travel
 * by the two lazy endpoints named here, never as a prop. The same for every
 * viewer — the signed-in holder's own seat is a client fetch from `mineUrl`,
 * and a signed-in viewer's profile links on the seat card (D-RES-18) from
 * `profileLinksUrl`.
 *
 * `found: false` is the graceful shape for a plan the block may not show: an
 * unknown or another brand's id (the `BelongsToBrand` scope hides it), a
 * plan that is not published, or an event that is still a draft, unlisted or
 * archived — a static page is addressed by no event, so it owes the listing
 * rule `/shop` owes. The component renders nothing then.
 */
#[TypeScript]
final class PublicSeatplanResolvedData extends Data
{
    public function __construct(
        public readonly bool $found,
        public readonly ?string $planName,
        public readonly ?string $floorLabel,
        public readonly bool $showLegend,
        public readonly bool $showStations,
        public readonly bool $showAnnotations,
        public readonly ?string $planUrl,
        public readonly ?string $occupancyUrl,
        public readonly ?string $mineUrl,
        public readonly ?string $profileLinksUrl,
    ) {}

    /**
     * Named `of*` rather than `from*` on purpose: laravel-data routes every
     * public static `from*` method through its magic-creation resolver
     * (.ai/rules/data.md).
     */
    public static function ofPlan(Plan $plan, PublicSeatplanBlockData $payload): self
    {
        $route = ['event' => $plan->event_id, 'plan' => $plan->id];

        return new self(
            found: true,
            planName: $plan->name,
            floorLabel: $plan->floor_label,
            showLegend: $payload->showLegend,
            showStations: $payload->showStations,
            showAnnotations: $payload->showAnnotations,
            planUrl: route('resources.public-seatplan.plan', $route, absolute: false),
            occupancyUrl: route('resources.public-seatplan.occupancy', $route, absolute: false),
            mineUrl: route('resources.public-seatplan.mine', $route, absolute: false),
            profileLinksUrl: route('resources.public-seatplan.profile-links', $route, absolute: false),
        );
    }

    public static function notFound(): self
    {
        return new self(
            found: false,
            planName: null,
            floorLabel: null,
            showLegend: false,
            showStations: false,
            showAnnotations: false,
            planUrl: null,
            occupancyUrl: null,
            mineUrl: null,
            profileLinksUrl: null,
        );
    }
}
