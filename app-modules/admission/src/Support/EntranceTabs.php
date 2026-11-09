<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use InvalidArgumentException;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Queries\AttendeeEventQuery;
use Konventix\Admission\Queries\BadgeRulesEventQuery;
use Konventix\Admission\Queries\CheckInLogEventQuery;
use Konventix\Admission\Queries\EntranceSetupEventQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Query;

/**
 * The tabs of the console's Einlass page and the Query each tab's page finds
 * its event through (entrance PWA design §4, umbrella §4.3). A tab is offered
 * when `canQuery()` holds for that Query — the capability the page then
 * checks, so a tab and its page cannot drift. Order is display order and
 * redirect order: the page opens on the first tab the user may see. A tab
 * exists here only once its page does.
 *
 * The slug is also the route-name suffix: `admin.events.entrance.<slug>`.
 */
final class EntranceTabs
{
    /** @var array<string, class-string<Query<EventSummary>>> */
    private const array TABS = [
        'check-in' => AttendeeEventQuery::class,
        'devices' => EntranceSetupEventQuery::class,
        'label-stations' => EntranceSetupEventQuery::class,
        'checkpoints' => EntranceSetupEventQuery::class,
        'door-checks' => EntranceSetupEventQuery::class,
        'badge-rules' => BadgeRulesEventQuery::class,
        'log' => CheckInLogEventQuery::class,
    ];

    /**
     * The slugs the signed-in person may open, in display order; none
     * without a person.
     *
     * @return list<string>
     */
    public static function visible(): array
    {
        $dispatcher = app(ActionDispatcher::class);
        $visible = [];

        foreach (self::TABS as $slug => $query) {
            if ($dispatcher->canQuery($query)) {
                $visible[] = $slug;
            }
        }

        return $visible;
    }

    /**
     * The Query a tab's page finds its event through.
     *
     * @return class-string<Query<EventSummary>>
     */
    public static function eventQueryOf(string $slug): string
    {
        return self::TABS[$slug] ?? throw new InvalidArgumentException("There is no Einlass tab '{$slug}'.");
    }
}
