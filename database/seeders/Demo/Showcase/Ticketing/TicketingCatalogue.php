<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Ticketing;

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\AddSharedCouponCode;
use Konventix\Commerce\Actions\GenerateCouponCodes;
use Konventix\Commerce\Actions\SaveCoupon;
use Konventix\Commerce\Actions\SaveProduct;
use Konventix\Commerce\Data\CouponTargetData;
use Konventix\Commerce\Data\ProductVariantData;
use Konventix\Commerce\Data\SaveCouponData;
use Konventix\Commerce\Data\SaveProductData;
use Konventix\Commerce\Enums\AgeRestriction;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\PriceDisplay as CommercePriceDisplay;
use Konventix\Commerce\Enums\TaxClass as CommerceTaxClass;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Commerce\Settlement\SettlementProviders;
use Konventix\Platform\Pricing\PaymentMethodKeys;
use Konventix\Registration\Actions\CreateQuota;
use Konventix\Registration\Actions\CreateRegistrationType;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\PriceDeclarationData;
use Konventix\Registration\Data\QuotaData;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PriceDisplay;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Enums\SeatingMode;
use Konventix\Registration\Enums\TaxClass;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\InvitationToken;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Resources\Models\ResourceType;

/**
 * What each event offers (the `Catalogue` phase): its quotas and
 * registration types per STORY.md stage, the event's shop products, and on
 * the presale the coupons and the sponsors' invitation tokens.
 *
 * Every type and quota goes through Registration's own Actions
 * (`CreateQuota`, `CreateRegistrationType`, which syncs quotas and entry
 * conditions), every product and coupon through Commerce's. A seat type
 * carries the seating grant on the floor slice's category "Sitzplatz" and
 * the row ticket a row grant of exactly ten seats; without that category
 * (the floor slice did not run) the seat types are sold without a seat and
 * the row ticket is left out, said in a note — a grant cannot be added once
 * a type has sold (ADR-0060).
 *
 * Prices are gross, entered as the net the declaration stores (ADR-0017):
 * each net is the one whose 19 % gross rounds to the advertised euro.
 */
final class TicketingCatalogue
{
    /** @var array<int, numeric-string> gross euros => net amount */
    private const array NET = [
        20 => '16.81',
        29 => '24.37',
        30 => '25.21',
        35 => '29.41',
        42 => '35.29',
        290 => '243.70',
    ];

    public function __construct(private readonly TicketingPrerequisites $prerequisites) {}

    public function seed(ShowcaseEvent $showcase, ShowcaseContext $context): void
    {
        $category = $this->prerequisites->seatCategory($showcase->event);

        if ($category === null && $showcase->stage !== ShowcaseStage::Cancelled) {
            $context->note("Ticketing: seats and the 10er Reihe on {$showcase->event->slug} skipped, the floor slice's category \"Sitzplatz\" is missing.");
        }

        $quotas = $this->quotas($context, $this->quotaPlan($showcase->stage));

        foreach ($this->typePlan($context, $showcase, $category) as $definition) {
            $this->createType($context, $showcase, $definition, $quotas);
        }

        match ($showcase->stage) {
            ShowcaseStage::Presale => $this->presaleExtras($context, $showcase),
            ShowcaseStage::Live => $this->liveShop($context, $showcase),
            default => null,
        };
    }

    /**
     * The quotas of a stage, by name and capacity. Every type that grants
     * an admission draws on one, so the event has a ceiling (D-REG-26).
     *
     * @return array<string, int>
     */
    private function quotaPlan(ShowcaseStage $stage): array
    {
        return match ($stage) {
            ShowcaseStage::Archived => [TicketingNames::QUOTA_SEATS => 20, TicketingNames::QUOTA_VISITS => 10, TicketingNames::QUOTA_CREW => 5],
            ShowcaseStage::Concluded => [TicketingNames::QUOTA_SEATS => 40, TicketingNames::QUOTA_VISITS => 25, TicketingNames::QUOTA_CREW => 10],
            ShowcaseStage::Live => [TicketingNames::QUOTA_SEATS => 40, TicketingNames::QUOTA_ROWS => 30, TicketingNames::QUOTA_VISITS => 36, TicketingNames::QUOTA_CREW => 15],
            ShowcaseStage::Presale => [
                TicketingNames::QUOTA_SEATS => 80,
                TicketingNames::QUOTA_ROWS => 40,
                TicketingNames::QUOTA_VISITS => 20,
                TicketingNames::QUOTA_CREW => 15,
                TicketingNames::QUOTA_SPONSORS => 5,
            ],
            ShowcaseStage::Announced => [TicketingNames::QUOTA_SEATS => 80, TicketingNames::QUOTA_ROWS => 40, TicketingNames::QUOTA_VISITS => 20],
            ShowcaseStage::Planning => [TicketingNames::QUOTA_SEATS => 80, TicketingNames::QUOTA_VISITS => 20, TicketingNames::QUOTA_CREW => 15],
            ShowcaseStage::Cancelled => [TicketingNames::QUOTA_TOURNAMENT => 16, TicketingNames::QUOTA_VISITS => 10],
        };
    }

    /**
     * The types of a stage, in the order the console lists them.
     *
     * @return list<array<string, mixed>>
     */
    private function typePlan(ShowcaseContext $context, ShowcaseEvent $showcase, ?ResourceType $category): array
    {
        $start = $showcase->startsAt();
        $end = $showcase->endsAt();
        $now = $context->clock()->startedAt();
        $seatMethods = [SettlementProviders::BANK_TRANSFER, SettlementProviders::ON_SITE];

        $types = match ($showcase->stage) {
            ShowcaseStage::Archived, ShowcaseStage::Concluded => [
                $this->seat(TicketingNames::TYPE_SEAT, 30, $seatMethods, SettlementProviders::BANK_TRANSFER, $start->subDays(45), $start, 2),
                $this->visit(),
                $this->crew(),
            ],
            ShowcaseStage::Live => [
                $this->seat(TicketingNames::TYPE_SEAT, 35, [SettlementProviders::STRIPE, ...$seatMethods], SettlementProviders::STRIPE, $start->subDays(35), $end, 4),
                $this->row($start->subDays(35), $start->subDay()),
                $this->visit(),
                $this->crew(),
            ],
            ShowcaseStage::Presale => [
                $this->seat(TicketingNames::TYPE_EARLY_BIRD, 29, [SettlementProviders::BANK_TRANSFER, PaymentMethodKeys::INVOICE], SettlementProviders::BANK_TRANSFER, $now->subDays(28)->startOfDay(), $now->subDays(8)->startOfDay(), 1),
                $this->seat(TicketingNames::TYPE_SEAT, 35, [SettlementProviders::STRIPE, ...$seatMethods], SettlementProviders::STRIPE, $now->subDays(8)->startOfDay(), $start->subDays(14), 4),
                $this->row($now->subDays(8)->startOfDay(), $start->subDays(14)),
                $this->visit(),
                $this->crew(),
                $this->sponsor(),
                $this->seat(TicketingNames::TYPE_LATE_BIRD, 42, [SettlementProviders::STRIPE, SettlementProviders::BANK_TRANSFER], SettlementProviders::STRIPE, $start->subDays(14), $start, 2),
            ],
            ShowcaseStage::Announced => [
                $this->seat(TicketingNames::TYPE_SEAT, 35, [SettlementProviders::STRIPE, ...$seatMethods], SettlementProviders::STRIPE, $start->subMonthsNoOverflow(4), $start->subDays(14), 4),
                $this->row($start->subMonthsNoOverflow(4), $start->subDays(14)),
                $this->visit($start->subMonthsNoOverflow(4)),
            ],
            ShowcaseStage::Planning => [
                $this->seat(TicketingNames::TYPE_SEAT, 35, [SettlementProviders::STRIPE, ...$seatMethods], SettlementProviders::STRIPE, null, null, 4),
                $this->visit(),
                $this->crew(),
            ],
            ShowcaseStage::Cancelled => [
                $this->tournament($start->subDay()),
                $this->visit(),
            ],
        };

        return array_values(array_filter(array_map(
            fn (array $definition): ?array => $this->withSeating($definition, $category),
            $types,
        )));
    }

    /**
     * A paid seat ticket: one admission and, on a plan, one seat to pick;
     * the minimum age ticked on the form.
     *
     * @param  list<string>  $methods
     * @return array<string, mixed>
     */
    private function seat(string $name, int $gross, array $methods, string $default, ?CarbonImmutable $salesStart, ?CarbonImmutable $salesEnd, int $maxQuantity): array
    {
        return [
            'name' => $name,
            'kind' => 'seat',
            'visibility' => RegistrationVisibility::Public,
            'approval' => RegistrationApproval::None,
            'settlement' => RegistrationSettlement::Instant,
            'gate' => ConfirmationGate::OnPayment,
            'price' => $this->gross($gross),
            'methods' => $methods,
            'default' => $default,
            'terms' => 14,
            'max' => $maxQuantity > 1 ? $maxQuantity : null,
            'grants' => [new GrantData(kind: GrantKind::Admission, role: 'participant', quantity: 1)],
            'quota' => TicketingNames::QUOTA_SEATS,
            'condition' => true,
            'start' => $salesStart,
            'end' => $salesEnd,
        ];
    }

    /**
     * "10er Reihe" (ADR-0090): one whole row of ten seats for a clan, ten
     * tickets. The row is taken at the checkout; the clan names it later.
     *
     * @return array<string, mixed>
     */
    private function row(?CarbonImmutable $salesStart, ?CarbonImmutable $salesEnd): array
    {
        return [
            'name' => TicketingNames::TYPE_ROW,
            'kind' => 'row',
            'visibility' => RegistrationVisibility::Public,
            'approval' => RegistrationApproval::None,
            'settlement' => RegistrationSettlement::Instant,
            'gate' => ConfirmationGate::OnPayment,
            'price' => $this->gross(290),
            'methods' => [SettlementProviders::BANK_TRANSFER, PaymentMethodKeys::INVOICE],
            'default' => SettlementProviders::BANK_TRANSFER,
            'terms' => 14,
            'max' => null,
            'grants' => [new GrantData(kind: GrantKind::Admission, role: 'participant', quantity: 10)],
            'quota' => TicketingNames::QUOTA_ROWS,
            'condition' => true,
            'start' => $salesStart,
            'end' => $salesEnd,
        ];
    }

    /**
     * "Besuch": the free day visitor, no seat, confirmed on submission.
     *
     * @return array<string, mixed>
     */
    private function visit(?CarbonImmutable $salesStart = null): array
    {
        return [
            'name' => TicketingNames::TYPE_VISIT,
            'kind' => 'visit',
            'visibility' => RegistrationVisibility::Public,
            'approval' => RegistrationApproval::None,
            'settlement' => RegistrationSettlement::Free,
            'gate' => ConfirmationGate::OnSubmit,
            'price' => null,
            'methods' => [],
            'default' => null,
            'terms' => 0,
            'max' => 2,
            'grants' => [new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 1)],
            'quota' => TicketingNames::QUOTA_VISITS,
            'condition' => false,
            'start' => $salesStart,
            'end' => null,
        ];
    }

    /**
     * "Crew": a free application the orga approves.
     *
     * @return array<string, mixed>
     */
    private function crew(): array
    {
        return [
            'name' => TicketingNames::TYPE_CREW,
            'kind' => 'crew',
            'visibility' => RegistrationVisibility::Public,
            'approval' => RegistrationApproval::Required,
            'settlement' => RegistrationSettlement::Free,
            'gate' => ConfirmationGate::OnApproval,
            'price' => null,
            'methods' => [],
            'default' => null,
            'terms' => 0,
            'max' => null,
            'grants' => [new GrantData(kind: GrantKind::Admission, role: 'crew', quantity: 1)],
            'quota' => TicketingNames::QUOTA_CREW,
            'condition' => false,
            'start' => null,
            'end' => null,
        ];
    }

    /**
     * "Sponsor": invitation only, a package of two admissions on a
     * Rechnung payable in 30 days, net prices for businesses.
     *
     * @return array<string, mixed>
     */
    private function sponsor(): array
    {
        return [
            'name' => TicketingNames::TYPE_SPONSOR,
            'kind' => 'sponsor',
            'visibility' => RegistrationVisibility::InviteOnly,
            'approval' => RegistrationApproval::None,
            'settlement' => RegistrationSettlement::Invoice,
            'gate' => ConfirmationGate::OnSubmit,
            'price' => new PriceDeclarationData(unitAmountNet: '500.00', taxClass: TaxClass::Standard, display: PriceDisplay::Net),
            'methods' => [PaymentMethodKeys::INVOICE],
            'default' => null,
            'terms' => 30,
            'max' => null,
            'grants' => [new GrantData(kind: GrantKind::Admission, role: 'sponsor', quantity: 2)],
            'quota' => TicketingNames::QUOTA_SPONSORS,
            'condition' => false,
            'start' => null,
            'end' => null,
        ];
    }

    /**
     * The Turniertag's ticket: a tournament day in the gym, paid by
     * transfer, no seat plan.
     *
     * @return array<string, mixed>
     */
    private function tournament(CarbonImmutable $salesEnd): array
    {
        return [
            'name' => TicketingNames::TYPE_TOURNAMENT,
            'kind' => 'tournament',
            'visibility' => RegistrationVisibility::Public,
            'approval' => RegistrationApproval::None,
            'settlement' => RegistrationSettlement::Instant,
            'gate' => ConfirmationGate::OnPayment,
            'price' => $this->gross(20),
            'methods' => [SettlementProviders::BANK_TRANSFER],
            'default' => SettlementProviders::BANK_TRANSFER,
            'terms' => 14,
            'max' => null,
            'grants' => [new GrantData(kind: GrantKind::Admission, role: 'participant', quantity: 1)],
            'quota' => TicketingNames::QUOTA_TOURNAMENT,
            'condition' => true,
            'start' => null,
            'end' => $salesEnd,
        ];
    }

    /**
     * Adds the seating grant on the floor slice's category: a seat to pick
     * for a seat type, a row of exactly ten for the row ticket. Without the
     * category a seat type sells without a seat and the row ticket is left
     * out (a row grant needs a category).
     *
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>|null
     */
    private function withSeating(array $definition, ?ResourceType $category): ?array
    {
        if ($definition['kind'] === 'row') {
            if ($category === null) {
                return null;
            }

            $definition['grants'][] = new GrantData(
                kind: GrantKind::Seating,
                role: 'row',
                quantity: 1,
                resourceTypeIds: [(string) $category->getKey()],
                seatingMode: SeatingMode::Pick,
                rowSeatsMin: 10,
                rowSeatsMax: 10,
            );
        }

        if ($definition['kind'] === 'seat' && $category !== null) {
            $definition['grants'][] = new GrantData(
                kind: GrantKind::Seating,
                role: 'seat',
                quantity: 1,
                resourceTypeIds: [(string) $category->getKey()],
                seatingMode: SeatingMode::Pick,
            );
        }

        return $definition;
    }

    /**
     * @param  array<string, int>  $plan
     * @return array<string, Quota>
     */
    private function quotas(ShowcaseContext $context, array $plan): array
    {
        $quotas = [];

        foreach ($plan as $name => $capacity) {
            /** @var Quota $quota */
            $quota = $context->as('registration')->dispatch(
                CreateQuota::class,
                (string) $context->brand()->getKey(),
                new QuotaData(name: $name, capacity: $capacity),
            );

            $quotas[$name] = $quota;
        }

        return $quotas;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, Quota>  $quotas
     */
    private function createType(ShowcaseContext $context, ShowcaseEvent $showcase, array $definition, array $quotas): RegistrationType
    {
        $condition = $definition['condition']
            ? EntryCondition::query()->where('key', TicketingNames::CONDITION_MINIMUM_AGE)->value('id')
            : null;

        /** @var RegistrationType */
        return $context->as('registration')->dispatch(
            CreateRegistrationType::class,
            (string) $context->brand()->getKey(),
            new RegistrationTypeData(
                eventId: (string) $showcase->event->getKey(),
                name: $definition['name'],
                visibility: $definition['visibility'],
                approval: $definition['approval'],
                settlement: $definition['settlement'],
                confirmationGate: $definition['gate'],
                termsDays: $definition['terms'],
                maxQuantityPerRegistration: $definition['max'],
                grants: $definition['grants'],
                priceDeclaration: $definition['price'],
                quotaIds: isset($quotas[$definition['quota']]) ? [(string) $quotas[$definition['quota']]->getKey()] : [],
                entryConditionIds: $condition === null ? [] : [(string) $condition],
                salesStart: $definition['start']?->toIso8601String(),
                salesEnd: $definition['end']?->toIso8601String(),
                paymentMethods: $definition['methods'],
                defaultPaymentMethod: $definition['default'],
            ),
        );
    }

    private function gross(int $euros): PriceDeclarationData
    {
        return new PriceDeclarationData(unitAmountNet: self::NET[$euros], taxClass: TaxClass::Standard, display: PriceDisplay::Gross);
    }

    /**
     * The presale's extras: merch to pre-order and collect at the event,
     * the three coupons (one on sale, one expired, one to be redeemed in
     * `Sales`) and the sponsors' invitation tokens.
     */
    private function presaleExtras(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $merch = $this->category(TicketingNames::CATEGORY_MERCH);

        $this->product($context, $showcase, 'Demo-LAN T-Shirt', 'Schwarzes Shirt mit dem Demo-LAN-Logo auf der Brust. Vorbestellen und an der Abholung im Saal mitnehmen.', $merch, '16.81', CommerceTaxClass::Standard, [
            ['S', 20], ['M', 30], ['L', 30], ['XL', 15],
        ], fulfillment: FulfillmentType::PickupAtEvent);
        $this->product($context, $showcase, 'Demo-LAN Hoodie', 'Warmer Hoodie für lange Nächte in der Halle.', $merch, '33.61', CommerceTaxClass::Standard, [
            // The L is gone: the shop badges the size and greys it out.
            ['M', 10], ['L', 0],
        ], fulfillment: FulfillmentType::PickupAtEvent);
        $this->product($context, $showcase, 'Demo-LAN Tasse', 'Für den Kaffee an der Kaffeebar.', $merch, '8.40', CommerceTaxClass::Standard, [], stock: 50, fulfillment: FulfillmentType::PickupAtEvent);

        $this->coupons($context, $showcase);
        $this->sponsorTokens($showcase);
    }

    /**
     * The live edition's drinks and snacks, pre-ordered and collected at the
     * pickup point (F5b): one 16+ drink, deposits on the bottles and the
     * crate, one item sold out.
     */
    private function liveShop(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $drinks = $this->category(TicketingNames::CATEGORY_DRINKS);
        $snacks = $this->category(TicketingNames::CATEGORY_SNACKS);

        $this->product($context, $showcase, 'Club-Mate', 'Die Halle läuft auf Mate.', $drinks, '2.10', CommerceTaxClass::Standard, [
            ['0,5 l', 300, null, null],
            ['Kasten 20 × 0,5 l', 20, '35.29', '4.50'],
        ], deposit: '0.15', fulfillment: FulfillmentType::PickupAtEvent);
        $this->product($context, $showcase, 'Cola', 'Eiskalt aus dem Kühlschrank an der Abholung.', $drinks, '1.68', CommerceTaxClass::Standard, [['0,33 l', 200, null, null]], deposit: '0.25', fulfillment: FulfillmentType::PickupAtEvent);
        $this->product($context, $showcase, 'Wasser', 'Still oder mit Kohlensäure, sag es bei der Abholung.', $drinks, '0.84', CommerceTaxClass::Standard, [['0,5 l', 200, null, null]], deposit: '0.25', fulfillment: FulfillmentType::PickupAtEvent);
        $this->product($context, $showcase, 'Radler', 'Bier und Zitronenlimo, ab 16. Bring zur Abholung deinen Ausweis mit.', $drinks, '2.52', CommerceTaxClass::Standard, [['Radler 0,5 l', 120, null, null]], deposit: '0.25', age: AgeRestriction::From16, fulfillment: FulfillmentType::PickupAtEvent);
        $this->product($context, $showcase, 'Brezel', 'Frisch vom Bäcker nebenan.', $snacks, '1.40', CommerceTaxClass::Reduced, [], stock: 80, fulfillment: FulfillmentType::PickupAtEvent);
        $this->product($context, $showcase, 'Chips', 'Paprika, die große Tüte.', $snacks, '1.87', CommerceTaxClass::Reduced, [], stock: 60, fulfillment: FulfillmentType::PickupAtEvent);
        // Sold out on purpose: the shop's badge needs a real zero-stock row.
        $this->product($context, $showcase, 'Pizza-Stück', 'Das Blech von Samstagabend ist weg.', $snacks, '2.80', CommerceTaxClass::Reduced, [], stock: 0, fulfillment: FulfillmentType::PickupAtEvent);
    }

    /**
     * @param  numeric-string  $net
     * @param  list<array{0: string, 1: int, 2?: numeric-string|null, 3?: numeric-string|null}>  $variants  label, stock, own net price, own gross deposit
     * @param  numeric-string|null  $deposit
     */
    private function product(
        ShowcaseContext $context,
        ShowcaseEvent $showcase,
        string $name,
        string $description,
        ?ProductCategory $category,
        string $net,
        CommerceTaxClass $taxClass,
        array $variants,
        ?int $stock = null,
        ?string $deposit = null,
        AgeRestriction $age = AgeRestriction::None,
        FulfillmentType $fulfillment = FulfillmentType::None,
    ): void {
        $context->as('commerce')->dispatch(SaveProduct::class, $context->brand(), null, new SaveProductData(
            name: $name,
            // Slugs are unique per brand, and every live edition sells its own drinks.
            slug: Str::slug($name.' '.$showcase->event->slug),
            description: $description,
            eventId: (string) $showcase->event->getKey(),
            imageMediaId: null,
            taxClass: $taxClass,
            unitAmountNet: $net,
            priceDisplay: CommercePriceDisplay::Gross,
            published: true,
            stockCapacity: $variants === [] ? $stock : null,
            variants: array_map(
                fn (array $variant, int $position): ProductVariantData => new ProductVariantData(
                    id: null,
                    label: $variant[0],
                    sku: null,
                    unitAmountNet: $variant[2] ?? null,
                    stockCapacity: $variant[1],
                    position: $position,
                    depositGross: $variant[3] ?? null,
                ),
                $variants,
                array_keys($variants),
            ),
            categoryId: $category?->getKey() === null ? null : (string) $category->getKey(),
            ageRestriction: $age,
            depositGross: $deposit,
            fulfillmentType: $fulfillment,
        ));
    }

    private function category(string $name): ?ProductCategory
    {
        return ProductCategory::query()->where('name', $name)->first();
    }

    /**
     * Three coupons on the presale's seat ticket: "DEMO10" on sale now (try
     * it as Frieda), "SOMMER5" from last summer and expired, and
     * "Helferdank" with single-use codes, one of which `Sales` redeems.
     */
    private function coupons(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $seat = RegistrationType::query()
            ->where('event_id', $showcase->event->getKey())
            ->where('name', TicketingNames::TYPE_SEAT)
            ->first();

        if ($seat === null || Coupon::query()->where('name', TicketingNames::COUPON_ACTIVE)->exists()) {
            return;
        }

        $now = $context->clock()->startedAt();
        $onSeat = [new CouponTargetData(kind: CouponTargetKind::RegistrationType, targetId: (string) $seat->getKey())];

        $active = $this->coupon($context, TicketingNames::COUPON_ACTIVE, CouponKind::Percent, '10', $now->subDays(8)->startOfDay(), $showcase->startsAt()->subDays(14), $onSeat, maxUsesPerPerson: 1);
        $context->as('commerce')->dispatch(AddSharedCouponCode::class, $active, TicketingNames::COUPON_ACTIVE_CODE, null);

        $expired = $this->coupon($context, TicketingNames::COUPON_EXPIRED, CouponKind::AmountPerOrder, '5', $now->subDays(120)->startOfDay(), $now->subDays(60)->startOfDay(), [
            new CouponTargetData(kind: CouponTargetKind::Event, targetId: (string) $showcase->event->getKey()),
        ]);
        $context->as('commerce')->dispatch(AddSharedCouponCode::class, $expired, TicketingNames::COUPON_EXPIRED_CODE, 100);

        $thanks = $this->coupon($context, TicketingNames::COUPON_REDEEMED, CouponKind::Percent, '50', $now->subDays(8)->startOfDay(), $showcase->startsAt(), $onSeat, maxUses: 5);
        $context->as('commerce')->dispatch(GenerateCouponCodes::class, $thanks, 5);
    }

    /**
     * @param  list<CouponTargetData>  $targets
     */
    private function coupon(
        ShowcaseContext $context,
        string $name,
        CouponKind $kind,
        string $value,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
        array $targets,
        ?int $maxUses = null,
        ?int $maxUsesPerPerson = null,
    ): Coupon {
        /** @var Coupon */
        return $context->as('commerce')->dispatch(SaveCoupon::class, $context->brand(), null, new SaveCouponData(
            name: $name,
            kind: $kind,
            value: $value,
            combinable: false,
            startsAt: $startsAt->toIso8601String(),
            endsAt: $endsAt->toIso8601String(),
            minOrderGross: null,
            maxUses: $maxUses,
            maxUsesPerPerson: $maxUsesPerPerson,
            maxUnitsPerOrder: null,
            targets: $targets,
            audiences: [],
        ));
    }

    /**
     * The sponsors' invitations (D-COM-02): a personal single-use token for
     * Hexatech, which `Sales` spends, and an open one for every other
     * sponsor until a week before the doors open. No Action issues
     * invitation tokens (the console has no screen for it yet), so the rows
     * are written the way the module's own model writes them, with explicit
     * attributes (`BelongsToBrand` stamps the brand).
     */
    private function sponsorTokens(ShowcaseEvent $showcase): void
    {
        $sponsor = RegistrationType::query()
            ->where('event_id', $showcase->event->getKey())
            ->where('name', TicketingNames::TYPE_SPONSOR)
            ->first();

        if ($sponsor === null) {
            return;
        }

        foreach ([
            [TicketingNames::SPONSOR_PERSONAL_TOKEN_LABEL, 1, null],
            [TicketingNames::SPONSOR_OPEN_TOKEN_LABEL, null, $showcase->startsAt()->subDays(7)],
        ] as [$label, $maxUses, $expiresAt]) {
            (new InvitationToken([
                'registration_type_id' => $sponsor->getKey(),
                'token' => Str::random(48),
                'label' => $label,
                'max_uses' => $maxUses,
                'expires_at' => $expiresAt,
            ]))->save();
        }
    }
}
