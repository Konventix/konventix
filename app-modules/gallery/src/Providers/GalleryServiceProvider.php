<?php

declare(strict_types=1);

namespace Konventix\Gallery\Providers;

use Illuminate\Support\Facades\Event;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Gallery\Access\GalleryAccess;
use Konventix\Gallery\Access\GalleryPresenter;
use Konventix\Gallery\Access\VisibleGalleries;
use Konventix\Gallery\Blocks\GalleriesBlock;
use Konventix\Gallery\Blocks\GallerySliderBlock;
use Konventix\Gallery\Data\GalleryTileData;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Events\GalleryImageProcessed;
use Konventix\Gallery\Interactions\GalleryImageSubjectType;
use Konventix\Gallery\Listeners\Metrics\RecordGalleryMetrics;
use Konventix\Gallery\Listeners\ProjectEventSummary;
use Konventix\Gallery\Media\GalleryUploadReferences;
use Konventix\Gallery\Metrics\GalleryMetrics;
use Konventix\Gallery\Queries\GalleriesQuery;
use Konventix\Gallery\Queries\GalleryImagesQuery;
use Konventix\Gallery\Search\GallerySearchSource;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Dashboard\DashboardCard;
use Konventix\Platform\Dashboard\DashboardCards;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Konventix\Platform\Media\UploadReferences;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Search\SearchRegistry;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class GalleryServiceProvider extends ModuleServiceProvider
{
    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'gallery';
    }

    public function boot(): void
    {
        parent::boot();

        $this->registerMetrics();
    }

    /**
     * One starting point per brand, materialised on activation and by
     * `permissions:sync`; Platform appends console entry.
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [DefaultRole::of('gallery.gallery-editor', 'Gallery Editor', ...Permission::cases())];
    }

    /**
     * Galleries in the console search (#677).
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new GallerySearchSource);
    }

    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(module: 'gallery', label: 'Galleries', url: '/admin/galleries', icon: 'images', order: 27, query: GalleriesQuery::class, area: NavigationItem::AREA_ADMIN, shortcut: 'p'),
            new NavigationItem(module: 'gallery', label: 'Gallery', url: '/gallery', icon: 'images', order: 30, area: NavigationItem::AREA_BRAND),
        );
    }

    /** Gallery's card in the dashboard's community zone (step-5 §6). */
    protected function registerDashboardCards(DashboardCards $cards): void
    {
        $cards->add(new DashboardCard(
            key: 'gallery.uploads',
            module: 'gallery',
            zone: DashboardCard::ZONE_COMMUNITY,
            component: 'gallery/dashboard/GalleryUploadsCard',
            endpoint: 'admin.dashboard.gallery.uploads',
            query: GalleryImagesQuery::class,
            order: 40,
        ));
    }

    /**
     * The event read model. Registered explicitly — modular event discovery
     * is off (.ai/rules/listeners.md) — and not gated, like every projection
     * of Event's facts: a brand switching Gallery on later must find its
     * events already here.
     */
    protected function registerListeners(): void
    {
        Event::listen(EventCreated::class, [ProjectEventSummary::class, 'handleCreated']);
        Event::listen(EventDetailsUpdated::class, [ProjectEventSummary::class, 'handleDetailsUpdated']);
        Event::listen(EventRescheduled::class, [ProjectEventSummary::class, 'handleRescheduled']);
        Event::listen(GalleryImageProcessed::class, RecordGalleryMetrics::class);
    }

    /**
     * Gallery images as interactions subjects (ADR-0076/0077).
     */
    protected function registerSubjectTypes(): void
    {
        $this->app->make(SubjectTypeRegistry::class)->register(new GalleryImageSubjectType);
    }

    /**
     * The "Galleries" and "Gallery slider" page blocks (#412).
     */
    protected function registerBlockTypes(): void
    {
        $this->app->make(BlockRegistry::class)->register(new GalleriesBlock);
        $this->app->make(BlockRegistry::class)->register(new GallerySliderBlock);
    }

    /**
     * Spec §7: an ended event's page lists its galleries the visitor may see.
     * `static fn`, resolving its services inside: the registry is a boot-time
     * singleton (`.ai/rules/providers.md`).
     */
    protected function registerSlots(): void
    {
        $this->app->make(SlotRegistry::class)->add(
            slot: 'event.landing.after',
            module: 'gallery',
            component: 'gallery/EventGalleriesSection',
            props: static function (array $context): array {
                $viewerId = auth()->id() === null ? null : (string) auth()->id();
                $galleries = app(VisibleGalleries::class)->forEndedEvent((string) $context['eventId'], $viewerId, now());

                return ['galleries' => array_map(
                    static fn (GalleryTileData $tile): array => $tile->toArray(),
                    app(GalleryPresenter::class)->tiles($galleries),
                )];
            },
            order: 80,
        );
    }

    /**
     * Gallery's metrics (ADR-0059): the catalogue entry here, the recorder in
     * registerListeners().
     */
    protected function registerMetrics(): void
    {
        $this->app->make(MetricCatalog::class)->register(...GalleryMetrics::definitions());
    }

    /**
     * Gallery visibility is memoised per request, so it is scoped, never a
     * singleton that outlives one under Octane.
     */
    protected function registerBindings(): void
    {
        $this->app->scoped(GalleryAccess::class);

        // The unattached-upload sweep asks before it deletes (#426).
        $this->app->tag([GalleryUploadReferences::class], UploadReferences::TAG);
    }
}
