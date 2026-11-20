<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseAdmissionSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseCompetitionSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseFloorSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseOperationsSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseProgrammeSlice;
use Database\Seeders\Demo\Showcase\Ticketing\TicketingNames;
use Database\Seeders\Demo\Showcase\Ticketing\TicketingSetUp;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\AssignHolder;
use Konventix\Admission\Models\Admission;
use Konventix\Commerce\Enums\FulfillmentStatus;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\CommerceBrandSettings;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Models\WaitingRoomSettings;
use Konventix\Commerce\Settlement\SettlementProviders;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Sales\EventCapacity;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Enums\WaitlistState;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\InvitationToken;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationAmendment;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Models\WaitlistEntry;
use Konventix\Resources\Actions\CreatePlan;
use Konventix\Resources\Actions\CreateResourceType;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Actions\SavePlan;
use Konventix\Resources\Data\PlanData;
use Konventix\Resources\Data\PlanDocumentData;
use Konventix\Resources\Data\PlanSaveData;
use Konventix\Resources\Data\ResourceTypeData;
use Konventix\Resources\Enums\CapacityMode;
use Konventix\Resources\Enums\CategoryToken;
use Konventix\Resources\Enums\PlanVersionSource;
use Konventix\Resources\Enums\StationType;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Models\SeatRow;
use Laravel\Pennant\Feature;

/*
 * The ticketing slice (#637): registration and commerce of the showcase
 * brand, per STORY.md stage. One seed for the whole file. The floor and
 * admission slices are still stubs on this branch, so the seed runs with
 * two stand-ins in their place that create only what this slice reads from
 * them by name (the brief's "Interfaces between slices"): the category
 * "Sitzplatz" on every event with seats, and on the presale and the live
 * edition a published plan "Saalplan" with the rows "Reihe A1", "Reihe A2",
 * "Reihe B1", "Reihe C1" and the pickup station "Abholung"; the live
 * edition's single tickets held by their buyers. The other three slices are
 * stubbed and the invoice and credit-note PDFs faked, so the file pins
 * Ticketing alone; ShowcaseIntegrationTest runs the real slices together.
 */
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());
    fakeShowcaseDocumentsForTest();
    stubShowcaseSlicesForTest([ShowcaseCompetitionSlice::class, ShowcaseProgrammeSlice::class, ShowcaseOperationsSlice::class]);

    seedShowcaseOncePerFileForTest($this, before: function (): void {
        app()->instance(ShowcaseFloorSlice::class, ticketingFloorStandInForTest());
        app()->instance(ShowcaseAdmissionSlice::class, ticketingAdmissionStandInForTest());
    });

    app(BrandContext::class)->set(showcaseBrandForTest());
});

/**
 * The floor slice's names, and nothing else: the seat category on every
 * event with seats, a published four-row plan with the pickup station on
 * the presale and the live edition.
 */
function ticketingFloorStandInForTest(): ShowcaseSlice
{
    return new class implements ShowcaseSlice
    {
        public function setUp(ShowcaseContext $context): void {}

        public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
        {
            if ($phase !== ShowcasePhase::Floor || $event->stage === ShowcaseStage::Cancelled) {
                return;
            }

            $resources = $context->as('resources');

            /** @var ResourceType $category */
            $category = $resources->dispatch(CreateResourceType::class, (string) $context->brand()->getKey(), new ResourceTypeData(
                eventId: (string) $event->event->getKey(),
                name: TicketingNames::FLOOR_SEAT_CATEGORY,
                slug: 'sitzplatz',
                mode: CapacityMode::Unit,
                holdMinutes: 15,
                description: null,
                token: CategoryToken::Accent,
                symbol: null,
                sortOrder: 0,
                defaultShape: null,
            ));

            if (! in_array($event->stage, [ShowcaseStage::Presale, ShowcaseStage::Live], true)) {
                return;
            }

            /** @var Plan $plan */
            $plan = $resources->dispatch(CreatePlan::class, (string) $context->brand()->getKey(), new PlanData(
                eventId: (string) $event->event->getKey(),
                name: 'Saalplan',
                floorLabel: null,
                widthMm: 30000,
                heightMm: 20000,
            ), null);

            $document = $plan->document->toArray();

            foreach (['Reihe A1', 'Reihe A2', 'Reihe B1', 'Reihe C1'] as $row => $label) {
                $rowId = (string) Str::ulid();
                $document['seatRows'][] = ['id' => $rowId, 'label' => $label, 'groupsOnly' => false];

                for ($seat = 1; $seat <= 10; $seat++) {
                    $ref = sprintf('%s-%02d', str_replace('Reihe ', '', $label), $seat);
                    $document['elements'][] = [
                        'id' => (string) Str::ulid(),
                        'kind' => 'place',
                        'parentId' => null,
                        'ref' => $ref,
                        'label' => $ref,
                        'layer' => 'default',
                        'x' => 2000 + $seat * 1000,
                        'y' => 3000 + $row * 2000,
                        'rotation' => 0,
                        'shape' => ['type' => 'rect', 'w' => 800, 'h' => 800, 'radius' => null, 'rx' => null, 'ry' => null, 'points' => null],
                        'resourceTypeId' => (string) $category->getKey(),
                        'accessible' => false,
                        'detached' => false,
                        'blocked' => false,
                        'seatRowId' => $rowId,
                    ];
                }
            }

            $document['elements'][] = [
                'id' => (string) Str::ulid(),
                'kind' => 'station',
                'parentId' => null,
                'label' => TicketingNames::FLOOR_PICKUP_STATION,
                'layer' => 'default',
                'x' => 1000,
                'y' => 1000,
                'rotation' => 0,
                'shape' => ['type' => 'point'],
                'stationType' => StationType::Pickup->value,
                'active' => true,
            ];

            $resources->dispatch(SavePlan::class, $plan, new PlanSaveData(
                expectedVersion: $plan->version,
                document: PlanDocumentData::from($document),
                resolutions: [],
            ), null, PlanVersionSource::Editor);

            $resources->dispatch(PublishPlan::class, $plan->fresh());
        }

        public function finish(ShowcaseContext $context): void {}
    };
}

/**
 * The admission slice's named holders, on the live edition only: every
 * confirmed single ticket held by its buyer.
 */
function ticketingAdmissionStandInForTest(): ShowcaseSlice
{
    return new class implements ShowcaseSlice
    {
        public function setUp(ShowcaseContext $context): void {}

        public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
        {
            if ($phase !== ShowcasePhase::Entries || $event->stage !== ShowcaseStage::Live) {
                return;
            }

            $registrations = Registration::query()
                ->where('event_id', $event->event->getKey())
                ->where('status', RegistrationStatus::Confirmed)
                ->where('quantity', 1)
                ->get();

            foreach ($registrations as $registration) {
                $admission = Admission::query()->where('registration_id', $registration->getKey())->whereNull('holder_user_id')->first();

                if ($admission !== null) {
                    $context->as('admission')->dispatch(AssignHolder::class, $admission, (string) $registration->registrant_user_id, AssignHolder::ACTOR_MANAGER, (string) $registration->registrant_user_id);
                }
            }
        }

        public function finish(ShowcaseContext $context): void {}
    };
}

function ticketingEventForTest(ShowcaseStage $stage): Event
{
    return $stage === ShowcaseStage::Live
        ? Event::query()->where('slug', 'like', ShowcaseStage::LIVE_SLUG_PREFIX.'%')->sole()
        : Event::query()->where('slug', $stage->slug(now()))->sole();
}

function ticketingTypeForTest(ShowcaseStage $stage, string $name): RegistrationType
{
    return RegistrationType::query()->where('event_id', ticketingEventForTest($stage)->getKey())->where('name', $name)->sole();
}

function ticketingPersonaForTest(Persona $persona): User
{
    return User::query()->where('email', $persona->email())->sole();
}

/**
 * @return list<Registration>
 */
function ticketingRegistrationsOfForTest(Persona $persona, ShowcaseStage $stage): array
{
    return Registration::query()
        ->where('event_id', ticketingEventForTest($stage)->getKey())
        ->where('registrant_user_id', ticketingPersonaForTest($persona)->getKey())
        ->with('registrationType')
        ->get()
        ->all();
}

function ticketingOrderOfForTest(Registration $registration): ?Order
{
    $orderId = OrderLine::query()->where('settles_kind', 'registration')->where('settles_ref', $registration->getKey())->value('order_id');

    return $orderId !== null
        ? Order::query()->find($orderId)
        : Order::query()->where('settles_type', 'registration')->where('settles_id', $registration->getKey())->first();
}

it('sets up the ways to pay, the brand settings, the shop categories and the entry condition', function () {
    $brand = showcaseBrandForTest();
    $accounts = SettlementAccount::liveAccountsFor((string) $brand->getKey())->keyBy('provider');

    expect($accounts->keys()->sort()->values()->all())->toBe([SettlementProviders::BANK_TRANSFER, SettlementProviders::ON_SITE, SettlementProviders::STRIPE])
        ->and($accounts[SettlementProviders::BANK_TRANSFER]->details)->toMatchArray([
            'account_holder' => TicketingSetUp::ACCOUNT_HOLDER,
            'iban' => TicketingSetUp::IBAN,
            'bic' => TicketingSetUp::BIC,
            'bank_name' => TicketingSetUp::BANK_NAME,
        ])
        // The Stripe flag holds no secret of its own (ADR-0058).
        ->and($accounts[SettlementProviders::STRIPE]->credentials)->toBeNull()
        ->and(CommerceBrandSettings::query()->where('brand_id', $brand->getKey())->value('default_payment_method'))->toBe(SettlementProviders::BANK_TRANSFER)
        // Configured, not switched on: nobody queues on a practice instance.
        ->and(WaitingRoomSettings::query()->where('brand_id', $brand->getKey())->exists())->toBeTrue()
        ->and(Feature::for($brand)->active('commerce:waiting-room'))->toBeFalse()
        ->and(ProductCategory::query()->orderBy('position')->pluck('name')->all())->toBe([TicketingNames::CATEGORY_DRINKS, TicketingNames::CATEGORY_SNACKS, TicketingNames::CATEGORY_MERCH])
        ->and(EntryCondition::query()->where('key', TicketingNames::CONDITION_MINIMUM_AGE)->exists())->toBeTrue();
});

it('offers each stage its catalogue', function () {
    $names = fn (ShowcaseStage $stage): array => RegistrationType::query()->where('event_id', ticketingEventForTest($stage)->getKey())->orderBy('created_at')->orderBy('id')->pluck('name')->all();

    expect($names(ShowcaseStage::Presale))->toBe(['Early Bird', 'Sitzplatz', '10er Reihe', 'Besuch', 'Crew', 'Sponsor', 'Late Bird'])
        ->and($names(ShowcaseStage::Live))->toBe(['Sitzplatz', '10er Reihe', 'Besuch', 'Crew'])
        ->and($names(ShowcaseStage::Concluded))->toBe(['Sitzplatz', 'Besuch', 'Crew'])
        ->and($names(ShowcaseStage::Archived))->toBe(['Sitzplatz', 'Besuch', 'Crew'])
        ->and($names(ShowcaseStage::Announced))->toBe(['Sitzplatz', '10er Reihe', 'Besuch'])
        ->and($names(ShowcaseStage::Planning))->toBe(['Sitzplatz', 'Besuch', 'Crew'])
        ->and($names(ShowcaseStage::Cancelled))->toBe(['Turnierticket', 'Besuch']);

    // The presale's sales windows: early bird over, the seat ticket on
    // sale, the late bird not yet; the announcement not on sale at all.
    expect(ticketingTypeForTest(ShowcaseStage::Presale, 'Early Bird')->isOnSale())->toBeFalse()
        ->and(ticketingTypeForTest(ShowcaseStage::Presale, 'Early Bird')->sales_end->isPast())->toBeTrue()
        ->and(ticketingTypeForTest(ShowcaseStage::Presale, 'Sitzplatz')->isOnSale())->toBeTrue()
        ->and(ticketingTypeForTest(ShowcaseStage::Presale, 'Late Bird')->sales_start->isFuture())->toBeTrue()
        ->and(ticketingTypeForTest(ShowcaseStage::Announced, 'Sitzplatz')->isOnSale())->toBeFalse();

    // Prices, payment methods and grants.
    $seat = ticketingTypeForTest(ShowcaseStage::Presale, 'Sitzplatz');
    $row = ticketingTypeForTest(ShowcaseStage::Presale, '10er Reihe');
    $sponsor = ticketingTypeForTest(ShowcaseStage::Presale, 'Sponsor');

    expect(round((float) $seat->price_declaration->unitAmountNet * 1.19, 2))->toBe(35.0)
        ->and(round((float) $row->price_declaration->unitAmountNet * 1.19, 2))->toBe(290.0)
        ->and($seat->payment_methods)->toBe([SettlementProviders::STRIPE, SettlementProviders::BANK_TRANSFER, SettlementProviders::ON_SITE])
        ->and($row->payment_methods)->toBe([SettlementProviders::BANK_TRANSFER, 'invoice'])
        ->and($sponsor->settlement->value)->toBe('invoice')
        ->and($sponsor->visibility->value)->toBe('invite_only')
        ->and(ticketingTypeForTest(ShowcaseStage::Presale, 'Crew')->approval->value)->toBe('required')
        ->and(ticketingTypeForTest(ShowcaseStage::Presale, 'Besuch')->settlement->value)->toBe('free')
        ->and($row->isRowTicket())->toBeTrue()
        ->and($row->rowGrant()?->rowSeatsMin)->toBe(10)
        ->and($row->rowGrant()?->rowSeatsMax)->toBe(10)
        ->and($row->admissionsPerUnit())->toBe(10)
        ->and($seat->entryConditions()->pluck('key')->all())->toBe([TicketingNames::CONDITION_MINIMUM_AGE])
        ->and(collect($seat->grants->toArray())->pluck('kind')->all())->toBe(['admission', 'seating']);

    // Every type that grants an admission draws on a quota of its own name.
    expect($seat->quotas()->pluck('name')->all())->toBe([TicketingNames::QUOTA_SEATS])
        ->and($row->quotas()->pluck('name')->all())->toBe([TicketingNames::QUOTA_ROWS])
        ->and(RegistrationType::query()->where('event_id', ticketingEventForTest(ShowcaseStage::Presale)->getKey())->get()
            ->every(fn (RegistrationType $type): bool => $type->quotas()->exists()))->toBeTrue();

    // The shop: the live edition's drinks and snacks, the presale's merch.
    expect(Product::query()->where('event_id', ticketingEventForTest(ShowcaseStage::Live)->getKey())->count())->toBe(7)
        ->and(Product::query()->where('event_id', ticketingEventForTest(ShowcaseStage::Presale)->getKey())->count())->toBe(3)
        ->and(Coupon::query()->pluck('name')->sort()->values()->all())->toBe([TicketingNames::COUPON_REDEEMED, TicketingNames::COUPON_EXPIRED, TicketingNames::COUPON_ACTIVE]);
});

it('sells the presale through the real checkout, in every order state', function () {
    $presale = ticketingEventForTest(ShowcaseStage::Presale);
    $orders = Order::query()->where('event_id', $presale->getKey())->get();

    // Anna and David paid their seat; Frieda has nothing.
    foreach ([Persona::Anna, Persona::David] as $persona) {
        $registration = collect(ticketingRegistrationsOfForTest($persona, ShowcaseStage::Presale))->sole();

        expect($registration->registrationType->name)->toBe('Sitzplatz')
            ->and($registration->status)->toBe(RegistrationStatus::Confirmed)
            ->and(ticketingOrderOfForTest($registration)?->status)->toBe(OrderStatus::Paid);
    }

    expect(Registration::query()->where('registrant_user_id', ticketingPersonaForTest(Persona::Frieda)->getKey())->exists())->toBeFalse();

    // Emil: a seat waiting for his transfer, and an early-bird Rechnung that is overdue and dunned.
    $emil = collect(ticketingRegistrationsOfForTest(Persona::Emil, ShowcaseStage::Presale))->keyBy(fn (Registration $registration): string => $registration->registrationType->name);
    $waiting = ticketingOrderOfForTest($emil['Sitzplatz']);
    $dunned = Invoice::query()->where('order_id', ticketingOrderOfForTest($emil['Early Bird'])?->getKey())->sole();

    expect($waiting?->status)->toBe(OrderStatus::Pending)
        ->and($waiting->pendingPersonSettledPayment()?->provider)->toBe(SettlementProviders::BANK_TRANSFER)
        ->and($emil['Sitzplatz']->payment_status)->toBe(PaymentStatus::Pending)
        ->and($dunned->dunning_level)->toBe(1)
        ->and($dunned->overdue_at)->not->toBeNull()
        ->and($dunned->due_on->isPast())->toBeTrue();

    // Every state STORY.md names.
    $transferDue = $orders->filter(fn (Order $order): bool => $order->status === OrderStatus::Pending
        && $order->pendingPersonSettledPayment()?->provider === SettlementProviders::BANK_TRANSFER);
    $overdue = $transferDue->filter(fn (Order $order): bool => $order->settlement_due_on?->isPast() === true);

    expect($orders->where('status', OrderStatus::Paid)->count())->toBeGreaterThanOrEqual(15)
        ->and($transferDue->count())->toBeGreaterThanOrEqual(3)
        ->and($overdue)->toHaveCount(1)
        ->and($orders->where('status', OrderStatus::Cancelled))->toHaveCount(1)
        ->and($orders->where('status', OrderStatus::Refunded))->toHaveCount(1)
        ->and(CreditNote::query()->where('order_id', $orders->firstWhere('status', OrderStatus::Refunded)->getKey())->exists())->toBeTrue()
        ->and($orders->filter(fn (Order $order): bool => $order->pendingPersonSettledPayment()?->provider === SettlementProviders::ON_SITE))->toHaveCount(1)
        ->and(Registration::query()->where('event_id', $presale->getKey())->where('quantity', '>', 1)->exists())->toBeTrue();

    // The coupons: one redeemed, the shared one still open, the old one expired.
    $redeemed = Coupon::query()->where('name', TicketingNames::COUPON_REDEEMED)->sole();
    $expired = Coupon::query()->where('name', TicketingNames::COUPON_EXPIRED)->sole();

    expect(CouponRedemption::query()->where('coupon_id', $redeemed->getKey())->where('state', 'spent')->count())->toBe(1)
        ->and($expired->ends_at->isPast())->toBeTrue()
        ->and(CouponRedemption::query()->where('coupon_id', Coupon::query()->where('name', TicketingNames::COUPON_ACTIVE)->value('id'))->exists())->toBeFalse();

    // Ben's row ticket: paid, ten tickets, on "Reihe B1".
    $ben = collect(ticketingRegistrationsOfForTest(Persona::Ben, ShowcaseStage::Presale))->sole();
    $claim = ResourceClaim::query()->where('registration_id', $ben->getKey())->whereNotNull('seat_row_id')->sole();

    expect($ben->registrationType->name)->toBe('10er Reihe')
        ->and($ben->status)->toBe(RegistrationStatus::Confirmed)
        ->and(ticketingOrderOfForTest($ben)?->status)->toBe(OrderStatus::Paid)
        ->and(Admission::query()->where('registration_id', $ben->getKey())->count())->toBe(10)
        ->and(SeatRow::query()->whereKey($claim->seat_row_id)->value('label'))->toBe(TicketingNames::BEN_ROW_PRESALE)
        ->and(Registration::query()->where('registration_type_id', $ben->registration_type_id)->where('status', RegistrationStatus::Confirmed)->count())->toBe(2);

    // Crew applications: approved, rejected, waiting.
    $crew = Registration::query()->where('registration_type_id', ticketingTypeForTest(ShowcaseStage::Presale, 'Crew')->getKey())->pluck('status')->countBy(fn (RegistrationStatus $status): string => $status->value)->all();

    // toEqual, not toBe: the query has no order, so the key order is the database's to choose (pipeline 4785).
    expect($crew)->toEqual(['confirmed' => 3, 'rejected' => 1, 'submitted' => 2]);

    // The sponsors: Hexatech by its personal invitation, paid, two booth
    // crew added free; Northwind by the open one, its Rechnung still open.
    $sponsor = ticketingTypeForTest(ShowcaseStage::Presale, 'Sponsor');
    $tokens = InvitationToken::query()->where('registration_type_id', $sponsor->getKey())->get()->keyBy('label');
    $sponsors = Registration::query()->where('registration_type_id', $sponsor->getKey())->get()->keyBy('organization_name');

    expect($tokens[TicketingNames::SPONSOR_PERSONAL_TOKEN_LABEL]->uses)->toBe(1)
        ->and($tokens[TicketingNames::SPONSOR_PERSONAL_TOKEN_LABEL]->isUsable())->toBeFalse()
        ->and($tokens[TicketingNames::SPONSOR_OPEN_TOKEN_LABEL]->isUsable())->toBeTrue()
        ->and(ticketingOrderOfForTest($sponsors['Hexatech GmbH'])?->status)->toBe(OrderStatus::Paid)
        ->and(RegistrationAmendment::query()->where('registration_id', $sponsors['Hexatech GmbH']->getKey())->exists())->toBeTrue()
        ->and(Admission::query()->where('registration_id', $sponsors['Hexatech GmbH']->getKey())->count())->toBe(4)
        ->and(ticketingOrderOfForTest($sponsors['Northwind Energy AG'])?->status)->toBe(OrderStatus::Pending)
        ->and(Invoice::query()->where('order_id', ticketingOrderOfForTest($sponsors['Northwind Energy AG'])?->getKey())->value('due_on')?->isFuture())->toBeTrue();

    // The hero's capacity bar and the ticket-stats block have a ceiling and a meaningful share.
    $capacity = app(EventCapacity::class)->forEvent((string) $presale->brand_id, (string) $presale->getKey());

    // 160 places on the quotas, less the two sponsor units Hexatech's
    // added booth crew hold without a registration of their own.
    expect($capacity)->not->toBeNull()
        ->and($capacity->total)->toBe(158)
        ->and($capacity->percentTaken())->toBeGreaterThanOrEqual(25)
        ->and($capacity->percentTaken())->toBeLessThanOrEqual(60);
});

it('runs the live edition: seats, rows, the cash desk, the waiting list and the pickups', function () {
    $live = ticketingEventForTest(ShowcaseStage::Live);

    foreach ([Persona::Anna, Persona::David] as $persona) {
        $registration = collect(ticketingRegistrationsOfForTest($persona, ShowcaseStage::Live))->sole();

        expect($registration->registrationType->name)->toBe('Sitzplatz')
            ->and(ticketingOrderOfForTest($registration)?->status)->toBe(OrderStatus::Paid)
            // Sold in the month before the doors opened.
            ->and($registration->submitted_at->lessThan(CarbonImmutable::instance($live->startsAtInstant())))->toBeTrue();
    }

    $ben = collect(ticketingRegistrationsOfForTest(Persona::Ben, ShowcaseStage::Live))->sole();
    $claim = ResourceClaim::query()->where('registration_id', $ben->getKey())->whereNotNull('seat_row_id')->sole();

    expect(SeatRow::query()->whereKey($claim->seat_row_id)->value('label'))->toBe(TicketingNames::BEN_ROW_LIVE);

    // The cash desk: two paid at the entrance (card terminal, cash), one still waiting.
    $doorOrders = Order::query()->where('event_id', $live->getKey())->get()
        ->filter(fn (Order $order): bool => Payment::query()->where('order_id', $order->getKey())->where('provider', SettlementProviders::ON_SITE)->exists());

    expect($doorOrders)->toHaveCount(3)
        ->and($doorOrders->where('status', OrderStatus::Paid))->toHaveCount(2)
        ->and($doorOrders->where('status', OrderStatus::Pending))->toHaveCount(1);

    // The day visitors sold out; a place freed and offered to the first in line.
    $visit = ticketingTypeForTest(ShowcaseStage::Live, 'Besuch');
    $waitlist = WaitlistEntry::query()->where('registration_type_id', $visit->getKey())->orderBy('queued_at')->get();

    expect($waitlist->pluck('state')->all())->toBe([WaitlistState::Offered, WaitlistState::Queued, WaitlistState::Queued])
        ->and($waitlist->first()->offer_expires_at->isFuture())->toBeTrue()
        ->and(Quota::query()->whereIn('id', $visit->quotas()->pluck('quotas.id'))->get()->every(fn (Quota $quota): bool => $quota->remaining() === 0))->toBeTrue();

    // About a hundred tickets on the live edition.
    expect(Admission::query()->where('event_id', $live->getKey())->count())->toBeGreaterThanOrEqual(90);

    // The drinks pre-orders, one at every step of the pickup point.
    $pickups = Order::query()->where('event_id', $live->getKey())->where('fulfillment_type', 'pickup_at_event')->orderBy('created_at')->get();
    $statuses = $pickups->map(fn (Order $order): array => OrderLine::query()->where('order_id', $order->getKey())->where('settles_kind', 'product')->orderBy('position')->pluck('fulfillment_status')->map->value->all())->all();

    expect($pickups)->toHaveCount(5)
        ->and($pickups->every(fn (Order $order): bool => $order->status === OrderStatus::Paid && $order->pickup_code !== null))->toBeTrue()
        ->and($statuses)->toBe([
            [FulfillmentStatus::Paid->value, FulfillmentStatus::Paid->value],
            [FulfillmentStatus::Prepared->value],
            [FulfillmentStatus::Prepared->value],
            [FulfillmentStatus::HandedOver->value],
            [FulfillmentStatus::Prepared->value],
        ]);
});

it('leaves the past editions settled, sold in their sales window', function () {
    foreach ([ShowcaseStage::Concluded, ShowcaseStage::Archived] as $stage) {
        $event = ticketingEventForTest($stage);
        $orders = Order::query()->where('event_id', $event->getKey())->get();
        $registrations = Registration::query()->where('event_id', $event->getKey())->get();
        $start = CarbonImmutable::instance($event->startsAtInstant());

        expect($orders->where('status', OrderStatus::Pending))->toHaveCount(0)
            ->and($orders->where('status', OrderStatus::Paid)->count())->toBeGreaterThanOrEqual(5)
            ->and($registrations->every(fn (Registration $registration): bool => $registration->submitted_at->between($start->subDays(31), $start)))->toBeTrue()
            ->and($registrations->where('status', RegistrationStatus::Submitted))->toHaveCount(0)
            ->and(collect(ticketingRegistrationsOfForTest(Persona::Anna, $stage))->sole()->status)->toBe(RegistrationStatus::Confirmed);
    }

    $rueckblick = ticketingEventForTest(ShowcaseStage::Concluded);

    expect(Order::query()->where('event_id', $rueckblick->getKey())->where('status', OrderStatus::Refunded)->count())->toBe(1)
        ->and(Registration::query()->where('event_id', $rueckblick->getKey())->count())->toBeGreaterThanOrEqual(35);
});

it('refunds the cancelled Turniertag after the cancellation, all but one', function () {
    $cancelled = ticketingEventForTest(ShowcaseStage::Cancelled);
    $orders = Order::query()->where('event_id', $cancelled->getKey())->get();
    $refunded = $orders->where('status', OrderStatus::Refunded);

    expect($orders)->toHaveCount(12)
        ->and(Registration::query()->where('event_id', $cancelled->getKey())->count())->toBe(20)
        ->and($refunded)->toHaveCount(11)
        ->and($orders->where('status', OrderStatus::Paid))->toHaveCount(TicketingNames::CANCELLED_PENDING_REFUNDS)
        ->and(CreditNote::query()->whereIn('order_id', $refunded->modelKeys())->count())->toBe(11)
        ->and($refunded->every(fn (Order $order): bool => $order->updated_at->greaterThanOrEqualTo($cancelled->cancelled_at)))->toBeTrue()
        ->and(Registration::query()->where('registration_type_id', ticketingTypeForTest(ShowcaseStage::Cancelled, 'Turnierticket')->getKey())->where('status', RegistrationStatus::Cancelled)->count())->toBe(11);
});

it('creates nothing of its own on a second run', function () {
    $brand = showcaseBrandForTest();
    $counts = fn (): array => [
        'accounts' => SettlementAccount::query()->count(),
        'categories' => ProductCategory::query()->count(),
        'conditions' => EntryCondition::query()->count(),
        'settings' => CommerceBrandSettings::query()->where('brand_id', $brand->getKey())->count(),
        'waiting-room' => WaitingRoomSettings::query()->where('brand_id', $brand->getKey())->count(),
        'types' => RegistrationType::query()->count(),
        'orders' => Order::query()->count(),
        'credit-notes' => CreditNote::query()->count(),
        'coupons' => Coupon::query()->count(),
    ];
    $before = $counts();

    [$exitCode] = runShowcaseSeedForTest();

    app(BrandContext::class)->set($brand);

    expect($exitCode)->toBe(0)
        ->and($counts())->toBe($before);
});

it('touches no other brand', function () {
    $demo = showcaseBrandForTest()->getKey();
    $others = Brand::query()->whereKeyNot($demo)->pluck('id');

    expect(SettlementAccount::withoutBrandScope()->whereIn('brand_id', $others)->exists())->toBeFalse()
        ->and(Order::withoutBrandScope()->whereIn('brand_id', $others)->exists())->toBeFalse()
        ->and(RegistrationType::withoutBrandScope()->whereIn('brand_id', $others)->exists())->toBeFalse();
});
