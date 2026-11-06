<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Providers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Konventix\Competition\Events\CompetitionAnnounced;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Events\CompetitionCreated;
use Konventix\Competition\Events\CompetitionDetailsChanged;
use Konventix\Competition\Events\CompetitionFinished;
use Konventix\Competition\Events\CompetitionPublished;
use Konventix\Competition\Events\CompetitionStarted;
use Konventix\Competition\Events\CompetitionUnpublished;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Platform\Enums\Permission as PlatformPermission;
use Konventix\Platform\Hub\HubCard;
use Konventix\Platform\Hub\HubRegistry;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Search\SearchRegistry;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Platform\Sponsors\SponsorDisplay;
use Konventix\Sponsoring\Actions\SyncCompetitionSponsors;
use Konventix\Sponsoring\Blocks\SponsorHeroBlock;
use Konventix\Sponsoring\Blocks\SponsorsBlock;
use Konventix\Sponsoring\Data\PublicSponsorData;
use Konventix\Sponsoring\Data\SponsorsCardData;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Hub\SponsorsCard;
use Konventix\Sponsoring\Listeners\ProjectCompetitionSummary;
use Konventix\Sponsoring\Listeners\ProjectEventSummary;
use Konventix\Sponsoring\Models\CompetitionSponsor;
use Konventix\Sponsoring\Models\CompetitionSummary;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Queries\SponsorsQuery;
use Konventix\Sponsoring\Search\SponsorSearchSource;
use Konventix\Sponsoring\Support\PublicSponsors;
use Konventix\Sponsoring\Support\SponsoringSponsorDisplay;
use Konventix\Sponsoring\Support\VisibleSponsors;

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
     * only carry its own module's capabilities and Platform's
     * (`DefaultRole::of()` refuses anything else) and Event ships none — Agenda's situation
     * exactly, answered the same way: a small role an operator hands to an
     * event organizer. Brand Admin is `everything` and holds both already.
     * Materialised on activation and by `permissions:sync`; Platform
     * appends console entry.
     *
     * The Sponsor Manager also holds `platform.view-media` (#664): a logo is
     * picked by media id from `list_media`, so without it the person who may
     * create a sponsor through the API or Claude cannot find the id. Read only:
     * uploading stays `manage-media`. Event Sponsors only selects, so it gets
     * none.
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::of('sponsoring.sponsor-manager', 'Sponsor Manager', PlatformPermission::ViewMedia, ...Permission::cases()),
            DefaultRole::of('sponsoring.event-sponsors', 'Event Sponsors', Permission::SelectEventSponsors),
        ];
    }

    /**
     * D-CSP-04: Sponsoring is the one module that can say how a sponsor
     * looks to another module. Platform binds `NoSponsorDisplay` with
     * `singletonIf`, so this wins whichever provider registers first.
     * `bind`, not a singleton: nothing here may outlive a request.
     */
    protected function registerBindings(): void
    {
        $this->app->bind(SponsorDisplay::class, SponsoringSponsorDisplay::class);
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
                query: SponsorsQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
        );
    }

    /**
     * The event read model (event sponsors design §3). Registered explicitly
     * — modular event discovery is off (.ai/rules/listeners.md) — and not
     * gated, like every projection of Event's facts; `event:replay-details`
     * backfills it. And the competition read model (competition sponsors and
     * prizes design §3), backfilled by `competition:announce-competitions`.
     */
    protected function registerListeners(): void
    {
        Event::listen(EventCreated::class, [ProjectEventSummary::class, 'handleCreated']);
        Event::listen(EventDetailsUpdated::class, [ProjectEventSummary::class, 'handleDetailsUpdated']);
        Event::listen(EventRescheduled::class, [ProjectEventSummary::class, 'handleRescheduled']);
        Event::listen(CompetitionCreated::class, [ProjectCompetitionSummary::class, 'handleCreated']);
        Event::listen(CompetitionAnnounced::class, [ProjectCompetitionSummary::class, 'handleAnnounced']);
        Event::listen(CompetitionDetailsChanged::class, [ProjectCompetitionSummary::class, 'handleDetailsChanged']);
        Event::listen(CompetitionPublished::class, [ProjectCompetitionSummary::class, 'handlePublished']);
        Event::listen(CompetitionUnpublished::class, [ProjectCompetitionSummary::class, 'handleUnpublished']);
        Event::listen(CompetitionStarted::class, [ProjectCompetitionSummary::class, 'handleStarted']);
        Event::listen(CompetitionFinished::class, [ProjectCompetitionSummary::class, 'handleFinished']);
        Event::listen(CompetitionCancelled::class, [ProjectCompetitionSummary::class, 'handleCancelled']);

        $this->registerLandingCacheBumps();
    }

    /**
     * The event page's sponsor wall lives in the `event:{id}` cache scope.
     * Moved after commit by the rows it reads: the event's selection, a
     * sponsor (for each event that selected it) and the event's window
     * (which decides whether inactive sponsors show). A creation is its own
     * hook, since `saved` sees no changes on an insert; a no-op save bumps
     * nothing. Closures, never observer objects with a constructor closure.
     */
    private function registerLandingCacheBumps(): void
    {
        $bump = static function (string $brandId, array $eventIds): void {
            foreach (array_unique($eventIds) as $eventId) {
                app(BrandCache::class)->bumpScopeAfterCommit($brandId, 'event:'.$eventId);
            }
        };
        $own = static fn (Model $row): array => [(string) $row->getAttribute('event_id')];
        $selectedBy = static fn (Model $sponsor): array => EventSponsor::withoutBrandScope()
            ->where('sponsor_id', $sponsor->getKey())
            ->pluck('event_id')
            ->map(strval(...))
            ->all();

        foreach ([EventSponsor::class, EventSummary::class] as $model) {
            $model::created(static fn (Model $row) => $bump((string) $row->getAttribute('brand_id'), $own($row)));
            $model::saved(static function (Model $row) use ($bump, $own): void {
                if ($row->wasChanged()) {
                    $bump((string) $row->getAttribute('brand_id'), $own($row));
                }
            });
            $model::deleted(static fn (Model $row) => $bump((string) $row->getAttribute('brand_id'), $own($row)));
        }

        Sponsor::saved(static function (Model $sponsor) use ($bump, $selectedBy): void {
            if ($sponsor->wasChanged()) {
                $bump((string) $sponsor->getAttribute('brand_id'), $selectedBy($sponsor));
            }
        });
        // The selection rows cascade away with the sponsor, before `deleted`.
        Sponsor::deleting(static fn (Model $sponsor) => $bump((string) $sponsor->getAttribute('brand_id'), $selectedBy($sponsor)));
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

    /**
     * The Sponsors section on the public event page (event sponsors design
     * §5 "Event page"), after the event's days and venues
     * (`event.landing.after`).
     * Props are resolved by a closure at render time so the logos are in the
     * first paint; `SlotRegistry::for()` runs it only where `sponsoring` is
     * on (ADR-0003 point 3). An empty list renders nothing.
     */
    protected function registerSlots(): void
    {
        $this->app->make(SlotRegistry::class)->add(
            slot: 'event.landing.after',
            module: 'sponsoring',
            component: 'sponsoring/EventSponsorsSection',
            // Cached per event (60 s) and bumped by the observers in
            // `registerListeners()`; nothing in it depends on the viewer.
            props: static fn (array $context): array => [
                'sponsors' => app(BrandCache::class)->rememberIn(
                    (string) app(BrandContext::class)->id(),
                    'event:'.$context['eventId'],
                    'sponsors',
                    static fn (): array => array_map(
                        static fn (PublicSponsorData $sponsor): array => $sponsor->toArray(),
                        app(PublicSponsors::class)->of(app(VisibleSponsors::class)->forEvent((string) $context['eventId'], now())),
                    ),
                    60,
                ),
            ],
            order: 90,
        );

        // The competition editor's link to Competition › Sponsors
        // (competition sponsors and prizes design §4, ruling R9). Competition
        // names no Sponsoring route (ADR-0004); it renders what this slot
        // hands it, resolved with the competition's brand set, so the
        // registry's module gate answers for that brand. No link without the
        // capability, or for a competition this module has not heard of yet
        // (its page would 404 until `competition:announce-competitions`).
        $this->app->make(SlotRegistry::class)->add(
            slot: 'competition.admin.edit',
            module: 'sponsoring',
            component: 'sponsoring/admin/CompetitionSponsorsLink',
            props: static function (array $context): array {
                $brandId = (string) ($context['brandId'] ?? '');
                $competitionId = (string) ($context['competitionId'] ?? '');
                $known = CompetitionSummary::withoutBrandScope()->forBrand($brandId)->where('competition_id', $competitionId)->exists();
                $user = auth()->user();
                // The capability of the Action behind the page, asked of the
                // signed-in person (R3: no row the Action takes here).
                $mayLink = $known && $user !== null && Actor::fromPrincipal($user)->can(SyncCompetitionSponsors::capability());

                return [
                    'url' => $mayLink
                        ? route('admin.competitions.sponsors.edit', ['competition' => $competitionId], absolute: false)
                        : null,
                    'count' => CompetitionSponsor::withoutBrandScope()->forBrand($brandId)->where('competition_id', $competitionId)->count(),
                ];
            },
            order: 10,
        );
    }

    /**
     * The two page blocks (event sponsors design §5), contributed to
     * Platform's registry like Event's hero and Content's news block.
     * Platform owns pages, storage and rendering; its gate hides both
     * wherever `sponsoring` is off.
     */
    protected function registerBlockTypes(): void
    {
        $blocks = $this->app->make(BlockRegistry::class);

        $blocks->register(new SponsorsBlock);
        $blocks->register(new SponsorHeroBlock);
    }

    /**
     * Sponsors in the console search (#677, D-SRC-09), read through the
     * sponsor list's own Query.
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new SponsorSearchSource);
    }

    /**
     * D-MCP-05 (ADR-0096): this module's `/v1` endpoints as MCP tools (#664).
     * A logo is picked by media id from Platform's `list_media`; there is no
     * upload tool.
     *
     * Hints: an update overwrites, a delete removes (refused while anything
     * uses the sponsor), and a selection replaces the whole previous one, so
     * those are destructive; a create is neither. The descriptions of the two
     * selection writes say what a partial list does, because a model tends to
     * send only the sponsors it wants to add.
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('list_sponsors', 'sponsoring', 'api.v1.sponsors.index', 'List the sponsors of a brand'),
            new McpToolSpec('create_sponsor', 'sponsoring', 'api.v1.sponsors.store', 'Create a sponsor', 'logoMediaId (and the optional logoDarkMediaId) is a landscape image from list_media of the same brand.'),
            new McpToolSpec('update_sponsor', 'sponsoring', 'api.v1.sponsors.update', 'Replace a sponsor\'s details', 'Send every field: the sponsor is replaced as sent. Logos are media ids, landscape, of the same brand.', true, true),
            new McpToolSpec('delete_sponsor', 'sponsoring', 'api.v1.sponsors.destroy', 'Delete a sponsor', 'Refused with in_use while an event or competition has chosen it, a prize names it or a page shows it; deactivate it instead.', true, true),
            new McpToolSpec('get_event_sponsors', 'sponsoring', 'api.v1.events.sponsors.show', 'Show the sponsors chosen for an event'),
            new McpToolSpec('set_event_sponsors', 'sponsoring', 'api.v1.events.sponsors.set', 'Replace the sponsors chosen for an event', 'Replaces the whole selection with sponsorIds, in that order: sponsors not named are removed from it. Read it first and send the full list.', true, true),
            new McpToolSpec('get_competition_sponsors', 'sponsoring', 'api.v1.competitions.sponsors.show', 'Show the sponsors chosen for a competition'),
            new McpToolSpec('set_competition_sponsors', 'sponsoring', 'api.v1.competitions.sponsors.set', 'Replace the sponsors chosen for a competition', 'Replaces the whole selection with sponsorIds, in that order: sponsors not named are removed from it. Read it first and send the full list.', true, true),
        );
    }
}
