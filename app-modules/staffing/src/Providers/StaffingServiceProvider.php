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
use Konventix\Staffing\Gdpr\StaffingGdprHandler;
use Konventix\Staffing\Listeners\ProjectEventSummary;
use Konventix\Staffing\Listeners\ProjectStafferMembership;
use Konventix\Staffing\Listeners\ProjectStafferProfile;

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
