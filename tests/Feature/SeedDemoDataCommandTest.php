<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EntranceSigningKey;
use Konventix\Admission\Models\EventStation;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PickupProgress;
use Konventix\Commerce\Fulfillment\PickupOrderViews;
use Konventix\Commerce\Fulfillment\PickupPoints;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Competition\Models\Entrant;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\EventDay;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceType;
use Konventix\Staffing\Models\Team;
use Laravel\Pennant\Feature;

/*
 * The demo seed's heaviest slices: the two archetypes built from one code
 * path, their venues and event lifecycle, and the entrance data. Split out of
 * one file that ran 92s and set the floor for the whole parallel suite (#262)
 * — paratest hands out whole files, so a file is only as splittable as the
 * tests in it. The lighter assertions live in SeedDemoDataSlicesTest, the
 * settlement chain and the tests that need a run of their own in
 * SeedDemoDataOwnRunTest, the 1,200-member rush fixture in
 * SeedDemoRushCommandTest, and the helpers all of them call in
 * tests/Helpers.php.
 *
 * One seed for the whole file (#585): two brands, so the LAN party and the
 * trade fair come out of the same run; two events, because a second edition
 * is months away, its days do not contain today, and a seed that tried to
 * scan it anyway used to abort the whole run on the signing key's validity
 * window — and because the lifecycle slice needs a published edition next to
 * the running one. The file's first test seeds, the others start from it
 * (`seedDemoDataOncePerFileForTest()`, `Tests\SharedSeed`).
 */
// The seed writes real files through StoreMediaUpload; without a fake disk
// every run of this suite litters the configured media storage. Faked by the
// deployment's configured name rather than 'media' literally: a checkout that
// points MEDIA_DISK at S3 must still be tested against the disk uploads
// actually land on.
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());

    seedDemoDataOncePerFileForTest($this, registrations: 12, events: 2, brands: 2);
});

/**
 * The definition of done names two events, and they are not the same shape:
 * SXLan is a LAN party, Xpertise a trade fair. Both must come out of the same
 * seed with no code path of their own — everything that differs between them
 * is configuration a brand's own operator could enter by hand
 * (`EventArchetype`).
 *
 * This is the test that would fail if an archetype ever grew a branch inside
 * a module instead of a value in the enum.
 */
it('seeds a LAN party and a trade fair from the same code', function () {
    $lan = seededDemoBrandForTest();
    $fair = seededDemoFairBrandForTest();

    expect($lan)->not->toBeNull()
        ->and($fair)->not->toBeNull();

    // Module activation is the one structural difference (ADR-0003): a trade
    // fair runs no tournaments, so the gate is closed for it — which is also
    // the only way a seed demonstrates the gate at all.
    $gate = app(ModuleGate::class);
    expect(Feature::for($lan)->active($gate->featureName('competition')))->toBeTrue()
        ->and(Feature::for($fair)->active($gate->featureName('competition')))->toBeFalse()
        // Everything else they agree on.
        ->and(Feature::for($fair)->active($gate->featureName('resources')))->toBeTrue()
        ->and(Feature::for($fair)->active($gate->featureName('staffing')))->toBeTrue();

    // The LAN archetype sells merch, the trade fair does not (ADR-0080: the
    // shop is on everywhere; what differs is whether it has anything in it).
    expect(Product::withoutBrandScope()->where('brand_id', $lan->getKey())->count())->toBe(5)
        ->and(Product::withoutBrandScope()->where('brand_id', $fair->getKey())->count())->toBe(0);

    // F5a: the merch sits under categories, so the category console and the
    // grouped shop have rows to render against; the fair has none.
    expect(ProductCategory::withoutBrandScope()->where('brand_id', $lan->getKey())->orderBy('position')->pluck('name')->all())->toBe(['Apparel', 'Prints', 'Drinks'])
        ->and(Product::withoutBrandScope()->where('brand_id', $lan->getKey())->whereNull('category_id')->count())->toBe(0)
        ->and(ProductCategory::withoutBrandScope()->where('brand_id', $fair->getKey())->count())->toBe(0);

    // F5b (ADR-0087): drinks to collect at the first event, whose plan carries
    // the one published pickup station Commerce learnt from StationChanged,
    // and a lanyard collected at the operator's address.
    $drinks = Product::withoutBrandScope()->where('brand_id', $lan->getKey())->where('slug', 'club-mate')->sole();

    expect($drinks->fulfillment_type)->toBe(FulfillmentType::PickupAtEvent)
        ->and($drinks->event_id)->not->toBeNull()
        ->and(app(PickupPoints::class)->forEvent($lan->getKey(), (string) $drinks->event_id)->name())->toBe('Infopoint')
        ->and(Product::withoutBrandScope()->where('brand_id', $lan->getKey())->where('slug', 'lanyard')->sole()->fulfillment_type)->toBe(FulfillmentType::Pickup);

    // F5c/F5d (D-COM-22, D-COM-24): paid pre-orders of the drinks, bought by
    // ticket holders and paid by booking, one at each step — paid, prepared,
    // partly handed over, done, and a 16+ one — so the order page has a code
    // and a QR and the pickup point's console has a row in every status; the
    // fair sells no drinks and has none.
    $pickups = Order::withoutBrandScope()->where('brand_id', $lan->getKey())->where('fulfillment_type', FulfillmentType::PickupAtEvent->value)->orderBy('id')->get();
    $progress = app(PickupOrderViews::class)->forOrders($pickups);

    expect($pickups)->toHaveCount(5)
        ->and($pickups->every(fn (Order $order): bool => $order->status === OrderStatus::Paid && $order->event_id === $drinks->event_id))->toBeTrue()
        ->and($pickups->every(fn (Order $order): bool => preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', (string) $order->pickup_code) === 1))->toBeTrue()
        ->and(collect($progress)->map(fn ($view) => $view->progress)->countBy(fn (PickupProgress $step): string => $step->value)->all())
        ->toBe(['paid' => 1, 'prepared' => 2, 'partial' => 1, 'done' => 1])
        ->and(collect($progress)->contains(fn ($view): bool => $view->minimumAge === 16))->toBeTrue()
        ->and(OrderLine::withoutBrandScope()->whereIn('order_id', $pickups->modelKeys())->where('settles_kind', 'deposit')->exists())->toBeTrue()
        ->and(Order::withoutBrandScope()->where('brand_id', $fair->getKey())->where('fulfillment_type', FulfillmentType::PickupAtEvent->value)->exists())->toBeFalse();

    // Nothing was seeded behind the closed gate.
    expect(Entrant::withoutBrandScope()->where('brand_id', $fair->getKey())->count())->toBe(0)
        ->and(Entrant::withoutBrandScope()->where('brand_id', $lan->getKey())->count())->toBeGreaterThan(0);

    $lanEvent = seededDemoEventsForTest($lan)->firstWhere('state', EventLifecycleState::Running);
    $fairEvent = seededDemoEventsForTest($fair)->firstWhere('state', EventLifecycleState::Running);

    // The catalogue: players and sponsors against visitors and exhibitors.
    $lanTypes = RegistrationType::withoutBrandScope()->where('event_id', $lanEvent->getKey())->pluck('name');
    $fairTypes = RegistrationType::withoutBrandScope()->where('event_id', $fairEvent->getKey())->pluck('name');

    expect($lanTypes)->toContain('Player', 'Sponsor')
        ->and($lanTypes)->not->toContain('Visitor', 'Exhibitor')
        ->and($fairTypes)->toContain('Visitor', 'Exhibitor')
        ->and($fairTypes)->not->toContain('Player', 'Sponsor')
        // The shared half of the catalogue is shared.
        ->and($lanTypes)->toContain('Crew', 'Late bird', 'Supporter')
        ->and($fairTypes)->toContain('Crew', 'Late bird', 'Supporter');

    // The floor: a seat grid against booth rows and meeting rooms. Both carry
    // a booth, because that is what the trade type's resource claim binds to.
    $lanResources = ResourceType::withoutBrandScope()->where('event_id', $lanEvent->getKey())->pluck('name');
    $fairResources = ResourceType::withoutBrandScope()->where('event_id', $fairEvent->getKey())->pluck('name');

    expect($lanResources)->toContain('Seat', 'Booth', 'Locker')
        ->and($fairResources)->toContain('Booth', 'Meeting room', 'Locker')
        ->and($fairResources)->not->toContain('Seat');

    // A claim was fulfilled on both floors, whatever the noun.
    expect(ResourceBooking::withoutBrandScope()
        ->where('brand_id', $fair->getKey())
        ->whereNotNull('registration_id')
        ->count())->toBeGreaterThan(0);

    // Venues and day labels read like the event they belong to.
    expect(Venue::withoutBrandScope()->where('brand_id', $lan->getKey())->pluck('name'))
        ->toContain('SXLan Arena')
        ->and(Venue::withoutBrandScope()->where('brand_id', $fair->getKey())->pluck('name'))
        ->toContain('Xpertise Messehalle');

    expect(EventDay::withoutBrandScope()->where('event_id', $lanEvent->getKey())->pluck('label'))
        ->toContain('Doors & seating')
        ->and(EventDay::withoutBrandScope()->where('event_id', $fairEvent->getKey())->pluck('label'))
        ->toContain('Public day');

    // The roster's second team is the one that differs.
    expect(Team::withoutBrandScope()->where('event_id', $lanEvent->getKey())->pluck('name'))
        ->toContain('Entrance', 'Bar')
        ->and(Team::withoutBrandScope()->where('event_id', $fairEvent->getKey())->pluck('name'))
        ->toContain('Entrance', 'Info desk');

    // Both fairs settle money through the same chain; only the price differs.
    expect(Invoice::withoutBrandScope()->where('brand_id', $fair->getKey())->count())->toBeGreaterThan(0);
});

/**
 * Events go through the real lifecycle Actions, so the demo carries the
 * states the console's buttons move between — and the projections those
 * Actions emit.
 */
it('seeds venues, event days and the full event lifecycle', function () {
    $brand = seededDemoBrandForTest();

    expect(Venue::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(2);

    $events = seededDemoEventsForTest($brand)->get();

    // Two live editions plus last year's concluded one and a far-future draft.
    expect($events)->toHaveCount(4)
        ->and($events->pluck('state'))->toContain(
            EventLifecycleState::Running,
            EventLifecycleState::Published,
            EventLifecycleState::Concluded,
            EventLifecycleState::Draft,
        );

    // The current edition is open right now — today falls inside its days,
    // which is what lets the entrance slice scan against the real clock.
    $running = $events->firstWhere('state', EventLifecycleState::Running);

    expect($running->starts_at->isPast())->toBeTrue()
        ->and($running->ends_at->isFuture())->toBeTrue()
        ->and(EventDay::withoutBrandScope()->where('event_id', $running->getKey())->count())->toBe(3)
        ->and($running->venues()->count())->toBe(1);

    // `CreateEvent` emits `EventCreated`, which is what gives Resources an
    // interval to book against — nothing can be booked without it.
    expect(ResourceType::withoutBrandScope()->where('event_id', $running->getKey())->count())->toBe(3);
});

/**
 * Admissions are issued by Registration's confirmation; this slice adds what
 * the door itself owns, and the check-ins go through `RecordScan` with really
 * signed tokens so accept and reject rows carry genuine reasons.
 */
it('seeds checkpoints, entrance devices and real check-ins', function () {
    $brand = seededDemoBrandForTest();
    $live = seededDemoEventsForTest($brand)->firstWhere('state', EventLifecycleState::Running);

    expect(EntranceSigningKey::withoutBrandScope()
        ->where('brand_id', $brand->getKey())
        ->whereNull('retired_at')
        ->count())->toBe(1);

    // Every edition gets its doors; only the one standing open gets scans.
    expect(Checkpoint::withoutBrandScope()->where('event_id', $live->getKey())->count())->toBe(2)
        ->and(Checkpoint::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(4)
        // The main entrance of every edition is the pickup point (ADR-0087 point 6).
        ->and(Checkpoint::withoutBrandScope()->where('event_id', $live->getKey())->where('hands_over_pickups', true)->pluck('name')->all())->toBe(['Main entrance']);

    // D-ADM-09: the LAN's main entrance stands at the plan's one pickup
    // station, which Admission learnt from StationChanged like any other
    // consumer; the crew door stands nowhere.
    $pickupStation = EventStation::withoutBrandScope()->where('event_id', $live->getKey())->where('type', 'pickup')->sole();
    expect($pickupStation->isOnPlan())->toBeTrue()
        ->and(Checkpoint::withoutBrandScope()->where('event_id', $live->getKey())->pluck('station_id', 'name')->all())
        ->toBe(['Main entrance' => $pickupStation->id, 'Crew door' => null]);

    $devices = EntranceDevice::withoutBrandScope()->where('brand_id', $brand->getKey())->get();
    expect($devices)->toHaveCount(6)
        ->and($devices->whereNotNull('revoked_at'))->toHaveCount(2);

    $checkIns = CheckIn::withoutBrandScope()->where('brand_id', $brand->getKey())->get();
    expect($checkIns->where('result', CheckInResult::Accepted))->not->toBeEmpty()
        // A tampered token is rejected on signature, not admitted quietly.
        ->and($checkIns->where('result', CheckInResult::Rejected))->not->toBeEmpty()
        // Every accepted scan is bound to the event day it counted against.
        ->and($checkIns->where('result', CheckInResult::Accepted)->whereNull('event_day_id'))->toBeEmpty();

    // The claim-link lifecycle needs one live example claimed, not just
    // issued (#72, ADR-0061) — otherwise the holder's own /my/tickets page
    // is empty for every seeded account and nobody ever sees that screen
    // with data in it.
    $claimed = Admission::withoutBrandScope()
        ->where('event_id', $live->getKey())
        ->whereNotNull('holder_user_id')
        ->first();

    expect($claimed)->not->toBeNull()
        ->and(AdmissionClaimLink::withoutBrandScope()
            ->where('admission_id', $claimed->id)
            ->whereNotNull('claimed_at')
            ->exists())->toBeTrue();

    // A registration-derived admission always carries the registrant who
    // paid for it, holder or not (design 2026-09-11 §13 amendment).
    $confirmedRegistration = Registration::query()
        ->where('event_id', $live->getKey())
        ->where('status', RegistrationStatus::Confirmed)
        ->first();

    expect($confirmedRegistration)->not->toBeNull();

    $itsAdmissions = Admission::withoutBrandScope()
        ->where('registration_id', $confirmedRegistration->id)
        ->get();

    expect($itsAdmissions)->not->toBeEmpty()
        ->and($itsAdmissions->whereNull('buyer_user_id'))->toBeEmpty();
});
