<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Providers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Event;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Platform\Hub\HubCard;
use Konventix\Platform\Hub\HubRegistry;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Sponsoring\Data\SponsorsCardData;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Hub\SponsorsCard;
use Konventix\Sponsoring\Listeners\ProjectEventSummary;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class SponsoringServiceProvider extends ModuleServiceProvider
{
    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'sponsoring';
    }

    /**
     * D-SPO-08, ADR-0045: two starting points per brand. The spec asks for
     * `select-event-sponsors` on "event orga roles"; a default role may
     * only carry its own module's capabilities (`DefaultRole::of()`
     * refuses anything else) and Event ships none — Agenda's situation
     * exactly, answered the same way: a small role an operator hands to an
     * event organizer. Brand Admin is `everything` and holds both already.
     * Materialised on activation and by `permissions:sync`; Platform
     * appends console entry.
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::of('sponsoring.sponsor-manager', 'Sponsor Manager', ...Permission::cases()),
            DefaultRole::of('sponsoring.event-sponsors', 'Event Sponsors', Permission::SelectEventSponsors),
        ];
    }

    /**
     * The console entry (event sponsors design §4). Admin entries carry no
     * brand gate — there is no brand on that host — so the capability is the
     * only filter; with the module off for every brand in scope the list
     * answers 404 (`ScopesToOperator::operatorBrandIds()`), Staffing's rule.
     */
    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'sponsoring',
                label: 'Sponsors',
                url: '/admin/sponsors',
                icon: 'handshake',
                order: 26,
                permission: Permission::ManageSponsors->value,
                area: NavigationItem::AREA_ADMIN,
            ),
        );
    }

    /**
     * The event read model (event sponsors design §3). Registered explicitly
     * — modular event discovery is off (.ai/rules/listeners.md) — and not
     * gated, like every projection of Event's facts; `event:replay-details`
     * backfills it.
     */
    protected function registerListeners(): void
    {
        Event::listen(EventCreated::class, [ProjectEventSummary::class, 'handleCreated']);
        Event::listen(EventDetailsUpdated::class, [ProjectEventSummary::class, 'handleDetailsUpdated']);
        Event::listen(EventRescheduled::class, [ProjectEventSummary::class, 'handleRescheduled']);
    }

    /**
     * The live hub's Sponsors card (event sponsors design §5, D-SPO-06).
     * Registered at boot for every brand and hidden by the registry wherever
     * `sponsoring` is off (ADR-0003); no capability, the hub is already only
     * for admitted participants. The operator places or hides it per event
     * in the existing hub layout editor. Order 90: after the day's own
     * cards (Agenda 20, Community 30, Competition 40/41).
     *
     * `static fn` resolving the builder per request: the registry is a
     * singleton that outlives the request under Octane
     * (.ai/rules/providers.md).
     */
    protected function registerHub(): void
    {
        $this->app->make(HubRegistry::class)->add(new HubCard(
            module: 'sponsoring',
            key: 'sponsoring.sponsors',
            label: 'Sponsors',
            component: 'sponsoring/hub/SponsorsCard',
            payload: static fn (ActiveEventData $event, Authenticatable $user): ?SponsorsCardData => app(SponsorsCard::class)($event, $user),
            order: 90,
        ));
    }
}
