<?php

declare(strict_types=1);

namespace Konventix\Staffing\Providers;

use Illuminate\Support\Facades\Event;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDaysChanged;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Events\EventStarted;
use Konventix\Event\Events\EventUnpublished;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Gdpr\StaffingGdprHandler;
use Konventix\Staffing\Listeners\ProjectEventSummary;
use Konventix\Staffing\Listeners\ProjectStafferMembership;
use Konventix\Staffing\Listeners\ProjectStafferProfile;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Policies\AssignmentPolicy;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class StaffingServiceProvider extends ModuleServiceProvider
{
    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'staffing';
    }

    /**
     * ADR-0045, design §5: two starting points per brand. The lead runs the
     * roster — teams, roles, shifts and other people's assignments; the
     * helper sees the roster and claims or gives back their own shifts
     * (D-STF-01). Platform appends console entry (`platform.access-admin`)
     * to both on materialisation (#163 D-CON-06).
     *
     * Staffing is gateable, so the set waits for activation rather than
     * arriving with the brand (ADR-0063).
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::of('staffing.lead', 'Staffing Lead', ...Permission::cases()),
            DefaultRole::of('staffing.helper', 'Helper', Permission::ViewRoster, Permission::ClaimOwnShifts),
        ];
    }

    /**
     * @return array<class-string, class-string>
     */
    protected function policies(): array
    {
        return [
            Assignment::class => AssignmentPolicy::class,
        ];
    }

    /**
     * The console entry (design §4.5, ADR-0029). Admin entries carry no
     * brand gate — there is no brand on that host — so the capability is
     * the only filter; with the module off for every brand in scope the
     * chooser answers 404 (`ScopesToOperator::operatorBrandIds()`).
     */
    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'staffing',
                label: 'Staffing',
                url: '/admin/staffing',
                icon: 'users-round',
                order: 45,
                permission: Permission::ViewRoster->value,
                area: NavigationItem::AREA_ADMIN,
            ),
        );
    }

    /**
     * Registered unconditionally although the module is Pennant-gated:
     * whether a brand runs Staffing today has no bearing on rows it wrote
     * yesterday (ADR-0003 — registration is unconditional, activation is not).
     */
    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register(new StaffingGdprHandler);
    }

    /**
     * Staffing's read models of people, memberships and events (design
     * §3.1). This module may not read Identity's or Event's tables
     * (ADR-0004), so these projections are the only path by which any of it
     * arrives.
     *
     * Deliberately **not** gated on the module (Agenda's precedent): a brand
     * that switches Staffing on halfway through planning must find its
     * people and events already here.
     */
    protected function registerListeners(): void
    {
        Event::listen(UserRegistered::class, [ProjectStafferProfile::class, 'handle']);
        Event::listen(UserProfileUpdated::class, [ProjectStafferProfile::class, 'handle']);
        Event::listen(BrandMembershipProfileUpdated::class, [ProjectStafferMembership::class, 'handle']);

        Event::listen(EventCreated::class, [ProjectEventSummary::class, 'handleCreated']);
        Event::listen(EventDetailsUpdated::class, [ProjectEventSummary::class, 'handleDetailsUpdated']);
        Event::listen(EventRescheduled::class, [ProjectEventSummary::class, 'handleRescheduled']);
        Event::listen(EventDaysChanged::class, [ProjectEventSummary::class, 'handleDaysChanged']);

        Event::listen(EventAnnounced::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventPublished::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventUnpublished::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventStarted::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventConcluded::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventCancelled::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventArchived::class, [ProjectEventSummary::class, 'handleLifecycle']);
    }
}
