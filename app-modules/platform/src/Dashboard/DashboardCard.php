<?php

declare(strict_types=1);

namespace Konventix\Platform\Dashboard;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Konventix\Platform\Authorization\Query;

/**
 * One module card on the console dashboard (#503, addendum §7): where it
 * sits (`zone`), which Vue component draws it (`<module>/dashboard/<Name>`,
 * `lib/moduleComponents.ts`), which route answers its data (`endpoint`, a
 * route name, `admin.dashboard.<module>.<card>`), and which Query that
 * endpoint reads through. The page offers the card only to someone who may
 * run that Query — no card that loads and then answers 403.
 */
final readonly class DashboardCard
{
    public const string ZONE_OPERATOR = 'operator';

    public const string ZONE_NEXT_EVENT = 'next-event';

    public const string ZONE_TRENDS = 'trends';

    public const string ZONE_COMMUNITY = 'community';

    /** The fixed order of the page (spec "Zones"); attention sits between operator and next event. */
    public const array ZONES = [self::ZONE_OPERATOR, self::ZONE_NEXT_EVENT, self::ZONE_TRENDS, self::ZONE_COMMUNITY];

    /**
     * @param  class-string<Query<Model>>  $query
     */
    public function __construct(
        public string $key,
        public string $module,
        public string $zone,
        public string $component,
        public string $endpoint,
        public string $query,
        public int $order = 100,
    ) {
        if (! in_array($zone, self::ZONES, true)) {
            throw new InvalidArgumentException("Dashboard card {$key} names the unknown zone {$zone}.");
        }

        if (! in_array(Query::class, class_implements($query) ?: [], true)) {
            throw new InvalidArgumentException("Dashboard card {$key} reads through {$query}, which is not a Query.");
        }
    }

    /** Readiness refreshes while an event runs (spec "Freshness"); trends are cached. */
    public function isLive(): bool
    {
        return $this->zone === self::ZONE_NEXT_EVENT;
    }
}
