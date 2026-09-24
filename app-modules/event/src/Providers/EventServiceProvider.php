<?php

declare(strict_types=1);

namespace Konventix\Event\Providers;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Event\Blocks\CountdownBlock;
use Konventix\Event\Blocks\EventHeroBlock;
use Konventix\Event\Console\ReplayEventDetailsCommand;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Metrics\EventMetrics;
use Konventix\Event\Models\Event;
use Konventix\Event\Targets\EventTargetProvider;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Platform\Targets\TargetDirectory;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class EventServiceProvider extends ModuleServiceProvider
{
    /**
     * Kernel module: always active for every brand, never gated.
     */
    protected bool $gateable = false;

    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'event';
    }

    /**
     * Registered explicitly: modular discovers nothing under a module's
     * `src/Console`, and a replay command that silently failed to register
     * would look like "nothing to backfill". Console only — a web worker
     * never needs the command class loaded.
     */
    public function boot(): void
    {
        parent::boot();

        $this->registerMetrics();

        if ($this->app->runningInConsole()) {
            $this->commands([ReplayEventDetailsCommand::class]);
        }
    }

    /**
     * Event's one metric (ADR-0059, design §9): the public calendar
     * download counter. The host never learns this exists.
     */
    protected function registerMetrics(): void
    {
        $this->app->make(MetricCatalog::class)->register(...EventMetrics::definitions());
    }

    /**
     * Event's static-page block types (ADR-0003's cross-module proof: a
     * module contributes to Platform's block registry through the same
     * `registerBlockTypes()` hook Platform's own `text`/`hero`/`cards`
     * blocks use, without Platform knowing Event exists).
     */
    protected function registerBlockTypes(): void
    {
        $registry = $this->app->make(BlockRegistry::class);

        $registry->register(new EventHeroBlock);
        $registry->register(new CountdownBlock);
    }

    /**
     * Two shells, one registry (ADR-0029): the brand topbar gets the public
     * event list, the operator console gets event and venue management. The
     * brand entry carries no `permission` because the list it points at is
     * public — a visitor with no account must see it.
     */
    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'event',
                label: 'Events',
                url: '/events',
                icon: 'calendar',
                order: 10,
                area: NavigationItem::AREA_BRAND,
            ),
            new NavigationItem(
                module: 'event',
                label: 'Events',
                url: '/admin/events',
                icon: 'calendar',
                order: 15,
                permission: Permission::ViewEvents->value,
                area: NavigationItem::AREA_ADMIN,
            ),
            new NavigationItem(
                module: 'event',
                label: 'Venues',
                url: '/admin/venues',
                icon: 'map-pin',
                order: 16,
                permission: Permission::ViewVenues->value,
                area: NavigationItem::AREA_ADMIN,
            ),
        );
    }

    /**
     * Spec §7: the landing page has no action button today, so this is the
     * first entry `event.landing` carries. Styled after the seat picker's
     * primary-action link in Resources (`SeatSummarySlot.vue`'s "Choose
     * your seat"), so a visitor sees one consistent button treatment
     * across both public and account-page surfaces. No `feature:` gate:
     * Event is Kernel (`$gateable = false` above), never switched off.
     */
    protected function registerSlots(): void
    {
        $slots = $this->app->make(SlotRegistry::class);

        $slots->add(
            slot: 'event.landing',
            module: 'event',
            component: 'event/CalendarLink',
            props: static fn (array $context): array => [
                'eventSlug' => $context['eventSlug'],
            ],
            // After Registration's offers (order: 10, RegistrationServiceProvider)
            // — "add to calendar" is a secondary action once a visitor has
            // seen what is on sale, not the page's first call to action.
            order: 20,
        );
    }

    /**
     * The console's event selector (slice 18). Unarchived events only —
     * archived means put away — newest first, so the event an operator is
     * working on is at the top.
     */
    protected function registerConsoleEventSources(): void
    {
        $sources = $this->app->make(ConsoleEventSources::class);

        $sources->add(
            static fn (?string $brandId): array => array_values(
                Event::withoutBrandScope()
                    ->whereNull('archived_at')
                    ->when($brandId !== null, fn (Builder $query) => $query->forBrand($brandId))
                    ->orderByDesc('starts_at')
                    ->get(['id', 'name', 'brand_id'])
                    ->map(fn (Event $event): array => [
                        'id' => (string) $event->getKey(),
                        'name' => $event->name,
                        'brandId' => (string) $event->brand_id,
                    ])
                    ->all(),
            ),
        );

        // The console header's live pill (#342): every event in `running`
        // state, restricted to the admin host's own operator — Platform
        // hands this closure `null` for "every one of the operator's
        // brands" (HandleInertiaRequests::consoleSelection()), and unlike
        // the selector above there is no ambient brand-scoped session pick
        // to lean on, so the operator's own brand ids are read here
        // explicitly, the same escape hatch `ScopesToOperator` traits use
        // in other modules' console controllers. No operator resolved (a
        // request that never reached the admin host) answers nothing
        // rather than every brand's running events.
        $sources->addRunning(
            static function (?string $brandId): array {
                $operator = app(OperatorContext::class)->current();

                if ($operator === null) {
                    return [];
                }

                $operatorBrandIds = Brand::query()->where('operator_id', $operator->getKey())->pluck('id');

                return array_values(
                    Event::withoutBrandScope()
                        ->where('state', EventLifecycleState::Running)
                        ->whereIn('brand_id', $operatorBrandIds)
                        ->when($brandId !== null, fn (Builder $query) => $query->forBrand($brandId))
                        ->orderByDesc('starts_at')
                        ->get(['id', 'name', 'brand_id', 'slug'])
                        ->map(fn (Event $event): array => [
                            'id' => (string) $event->getKey(),
                            'name' => $event->name,
                            'brandId' => (string) $event->brand_id,
                            'slug' => $event->slug,
                        ])
                        ->all(),
                );
            },
        );
    }

    /**
     * The `event` kind of Platform's target registry (ADR-0066 §7.3,
     * D-CPL-11) — the same boot-time contribution pattern as the console
     * event source above, for a different registry. Event owns the rows;
     * whoever needs one named asks Platform, never this module.
     */
    protected function registerTargetProviders(): void
    {
        $this->app->make(TargetDirectory::class)->register(new EventTargetProvider);
    }
}
