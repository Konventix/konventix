<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Floor;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Resources\Actions\CreatePlanViewPreset;
use Konventix\Resources\Actions\CreateResourceType;
use Konventix\Resources\Actions\ImportPlanDocument;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Actions\ReservePlaceForOperator;
use Konventix\Resources\Data\PlanViewPresetSaveData;
use Konventix\Resources\Data\ResourceTypeData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\CapacityMode;
use Konventix\Resources\Enums\CategoryToken;
use Konventix\Resources\Exceptions\ResourceUnavailableException;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\PlanViewPreset;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Models\Station;

/**
 * The physical floor of each showcase event (the `Floor` phase): the seat
 * category "Sitzplatz", the "Saalplan" imported through Resources'
 * `ImportPlanDocument` (create and import in one transaction), published on
 * every public event, and the organiser's saved views of it on Demo-LAN
 * Vorverkauf and Live. In `Seating` the organisers reserve their
 * "Orga-Tisch". Every write is a Resources Action dispatched as
 * `resources:showcase-seed`; every step skips what exists.
 *
 * Demo-LAN Planung gets an unpublished copy of Vorverkauf's plan
 * ({@see Saalplan::copyOf()}), or the template where Vorverkauf has none.
 * Ankündigung's plan is published: the hall can be looked at before the
 * sale opens, nobody holds a claim to pick with yet.
 */
final class ShowcaseFloorPlans
{
    /**
     * The saved views of the organiser's plan view (D-RES-03), on the
     * stages people practise on: name, quarter turns, the plan point in the
     * middle (world millimetres), zoom, and the station a view was taken
     * from.
     *
     * @var list<array{name: string, turns: int, x: int, y: int, zoom: float, station: string|null}>
     */
    private const array VIEWS = [
        ['name' => 'Gesamtansicht', 'turns' => 0, 'x' => 17000, 'y' => 13000, 'zoom' => 1.0, 'station' => null],
        ['name' => 'Clan-Bereich', 'turns' => 0, 'x' => 6500, 'y' => 13050, 'zoom' => 2.0, 'station' => null],
        ['name' => 'Kaffeebar und Einzelplätze', 'turns' => 0, 'x' => 28500, 'y' => 11000, 'zoom' => 1.6, 'station' => null],
        ['name' => 'Blick von der Turnierleitung', 'turns' => 2, 'x' => 21100, 'y' => 2700, 'zoom' => 1.0, 'station' => 'Turnierleitung'],
    ];

    /**
     * The category and the plan of an event, published where the event is
     * public, with the saved views where people practise.
     *
     * Ends with an `ANALYZE` of the seat tables (#752): the seat rows, places
     * and bookings were just bulk-written and, in the same transaction or a
     * test's fresh database, carry no statistics. Without them the planner
     * runs `FittingSeatRows`' count (the next phase buys rows) as a nested
     * loop that rescans all occupying bookings per candidate row, quadratic in
     * the table (about 0.7 s at 3,400 rows, 9.5 s at 11,000); with them it
     * uses the per-row indexes. Statistics only, no row changes.
     */
    public function floor(ShowcaseEvent $event, ShowcaseContext $context): Plan
    {
        $type = $this->category($event, $context);
        $plan = $this->plan($event, $context);

        if ($event->stage !== ShowcaseStage::Planning && $plan->published_at === null) {
            $context->as('resources')->dispatch(PublishPlan::class, $plan);
        }

        if (in_array($event->stage, [ShowcaseStage::Presale, ShowcaseStage::Live], true)) {
            $this->views($plan, $context);
        }

        DB::statement('ANALYZE resource_seat_rows, resources, resource_bookings, resource_plans');

        $context->note(sprintf(
            '  Floor %s: %s with %d places of %s%s.',
            $event->event->slug,
            Saalplan::NAME,
            Resource::query()->where('plan_id', $plan->getKey())->count(),
            $type->name,
            $plan->refresh()->published_at === null ? ' (unpublished)' : '',
        ));

        return $plan;
    }

    /**
     * The organisers' own table: the four places of the "Orga-Tisch",
     * reserved through `ReservePlaceForOperator` — which consumes a unit of
     * the seat quota exactly as a sale would, so this runs once the quotas
     * exist (`Seating`). Attributed to the crew lead.
     */
    public function reserveOrgaTable(ShowcaseEvent $event, ShowcaseContext $context): int
    {
        $plan = $this->existingPlan($event);

        if ($plan === null || $plan->published_at === null) {
            return 0;
        }

        $places = Resource::query()
            ->where('plan_id', $plan->getKey())
            ->whereIn('ref', Saalplan::ORGA_TABLE_REFS)
            ->orderBy('ref')
            ->get();
        $lead = (string) ShowcaseCrew::lead($context)->getKey();
        $reserved = 0;

        foreach ($places as $place) {
            $occupied = ResourceBooking::query()
                ->where('resource_id', $place->getKey())
                ->whereIn('state', BookingState::occupyingValues())
                ->exists();

            if ($occupied) {
                continue;
            }

            try {
                $context->as('resources')->dispatch(ReservePlaceForOperator::class, $place, $lead);
                $reserved++;
            } catch (ResourceUnavailableException|ValidationException $exception) {
                $context->note("  Floor {$event->event->slug}: {$place->ref} not reserved ({$exception->getMessage()}).");
            }
        }

        return $reserved;
    }

    public function existingPlan(ShowcaseEvent $event): ?Plan
    {
        return Plan::query()
            ->where('event_id', $event->event->getKey())
            ->where('name', Saalplan::NAME)
            ->first();
    }

    private function category(ShowcaseEvent $event, ShowcaseContext $context): ResourceType
    {
        $existing = ResourceType::query()
            ->where('event_id', $event->event->getKey())
            ->where('slug', Saalplan::CATEGORY_SLUG)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        /** @var ResourceType */
        return $context->as('resources')->dispatch(
            CreateResourceType::class,
            $context->brand()->getKey(),
            new ResourceTypeData(
                eventId: $event->event->getKey(),
                name: Saalplan::CATEGORY_NAME,
                slug: Saalplan::CATEGORY_SLUG,
                mode: CapacityMode::Unit,
                holdMinutes: 15,
                description: 'Ein Platz an den LAN-Tischen: 80 cm Tischbreite, Strom und Netzwerkanschluss.',
                token: CategoryToken::Chart1,
                symbol: 'monitor',
                sortOrder: 0,
                defaultShape: null,
            ),
        );
    }

    private function plan(ShowcaseEvent $event, ShowcaseContext $context): Plan
    {
        $existing = $this->existingPlan($event);

        if ($existing !== null) {
            return $existing;
        }

        $document = $event->stage === ShowcaseStage::Planning
            ? $this->presaleCopy($context) ?? Saalplan::forStage($event->stage)
            : Saalplan::forStage($event->stage);

        /** @var Plan */
        return $context->as('resources')->dispatch(
            ImportPlanDocument::class,
            $context->brand()->getKey(),
            $event->event->getKey(),
            Saalplan::NAME,
            $document,
            Saalplan::categoryMap($document),
        );
    }

    /**
     * Vorverkauf's plan as the Planung edition's starting point.
     *
     * @return array<string, mixed>|null
     */
    private function presaleCopy(ShowcaseContext $context): ?array
    {
        $presale = $context->event(ShowcaseStage::Presale);
        $source = $presale === null ? null : Plan::query()
            ->where('event_id', $presale->getKey())
            ->where('name', Saalplan::NAME)
            ->first();

        if ($source === null) {
            return null;
        }

        // The stored JSON as it is: the same camelCase shape the cast reads,
        // without transforming two hundred elements through laravel-data.
        $document = json_decode((string) $source->getRawOriginal('document'), true, flags: JSON_THROW_ON_ERROR);

        return is_array($document) ? Saalplan::copyOf($document) : null;
    }

    private function views(Plan $plan, ShowcaseContext $context): void
    {
        $existing = PlanViewPreset::query()->where('plan_id', $plan->getKey())->pluck('name')->all();
        $stations = Station::query()->where('plan_id', $plan->getKey())->pluck('id', 'name');
        $lead = (string) ShowcaseCrew::lead($context)->getKey();

        foreach (self::VIEWS as $view) {
            if (in_array($view['name'], $existing, true)) {
                continue;
            }

            $context->as('resources')->dispatch(CreatePlanViewPreset::class, $plan, new PlanViewPresetSaveData(
                name: $view['name'],
                quarterTurns: $view['turns'],
                panX: $view['x'],
                panY: $view['y'],
                zoom: $view['zoom'],
                stationId: $view['station'] === null ? null : $stations->get($view['station']),
            ), $lead);
        }
    }
}
