<?php

declare(strict_types=1);

use Konventix\Event\Models\Event;
use Konventix\Platform\Data\EndPriceData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Pricing\EndPriceCalculator;
use Konventix\Platform\Sales\PublicTicketOffers;
use Konventix\Platform\Sales\TicketAvailability;
use Konventix\Registration\Data\PriceDeclarationData;
use Konventix\Registration\Enums\PriceDisplay;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Enums\TaxClass;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Offers\RegistrationPublicTicketOffers;

/**
 * Registration's binding of Platform's `Sales\PublicTicketOffers` (D-PUB-01,
 * #757): the ticket types Event's LAN Party Publishing document may list.
 * The central claim is a refusal: nothing a visitor cannot see and buy on
 * the public event page reaches a directory. Which types is
 * `PublicOffers::query()` (the landing page's own query), so the cases here
 * pin that the binding keeps asking it.
 */
function publicTicketOffersFor(Brand $brand, string $eventId): array
{
    return app(PublicTicketOffers::class)->forEvent((string) $brand->getKey(), $eventId);
}

it('is the binding Registration provides', function (): void {
    expect(app(PublicTicketOffers::class))->toBeInstanceOf(RegistrationPublicTicketOffers::class);
});

it('lists only the types a visitor can see and buy on the public page', function (): void {
    $brand = $this->withBrand();
    $event = Event::factory()->published()->create();
    $forEvent = RegistrationType::factory()->forEvent($event->getKey());

    $forEvent->create(['name' => 'Public weekend']);
    $forEvent->create(['name' => 'Link only', 'visibility' => RegistrationVisibility::Link]);
    $forEvent->create(['name' => 'Crew', 'visibility' => RegistrationVisibility::InviteOnly]);
    $forEvent->inviteOnly()->create(['name' => 'Invited guest']);
    $forEvent->salesWindow(start: now()->subMonth()->toDateTimeString(), end: now()->subDay()->toDateTimeString())->create(['name' => 'Sale over']);

    // A public type of another event of the brand, and of another brand.
    RegistrationType::factory()->forEvent(Event::factory()->published()->create()->getKey())->create(['name' => 'Other event']);

    expect(collect(publicTicketOffersFor($brand, $event->getKey()))->pluck('name')->all())->toBe(['Public weekend']);

    $other = Brand::factory()->create();
    expect(publicTicketOffersFor($other, $event->getKey()))->toBe([]);
});

it('prices a gross type at the end price, a net type at the net amount, a free type at zero', function (): void {
    $brand = $this->withBrand();
    $event = Event::factory()->published()->create();

    app()->bind(EndPriceCalculator::class, fn (): EndPriceCalculator => new class implements EndPriceCalculator
    {
        public function endPricesFor(string $brandId, array $lines): array
        {
            return array_map(
                fn (array $line): EndPriceData => new EndPriceData($line['unitAmountNet'], '35.70', '19.00', 'EUR', false),
                $lines,
            );
        }
    });

    $forEvent = RegistrationType::factory()->forEvent($event->getKey());
    $forEvent->priced('30.00', TaxClass::Standard, PriceDisplay::Gross)->create(['name' => 'A gross']);
    $forEvent->priced('30.00', TaxClass::Standard, PriceDisplay::Net)->create(['name' => 'B net']);
    $forEvent->create(['name' => 'C free']);

    $offers = collect(publicTicketOffersFor($brand, $event->getKey()))->keyBy('name');

    expect($offers['A gross']->price)->toBe('35.70')
        ->and($offers['A gross']->currency)->toBe('EUR')
        ->and($offers['B net']->price)->toBe('30.00')
        ->and($offers['C free']->price)->toBe('0.00')
        // No end price for a free type: the brand's currency stands in.
        ->and($offers['C free']->currency)->toBe($brand->currency);
});

it('falls back to the declared net amount where no end price can be computed', function (): void {
    $brand = $this->withBrand();
    $event = Event::factory()->published()->create();
    RegistrationType::factory()->forEvent($event->getKey())->create([
        'name' => 'Weekend',
        'price_declaration' => new PriceDeclarationData('19.00', TaxClass::Standard, PriceDisplay::Gross),
    ]);

    app()->bind(EndPriceCalculator::class, fn (): EndPriceCalculator => new class implements EndPriceCalculator
    {
        public function endPricesFor(string $brandId, array $lines): array
        {
            return array_fill(0, count($lines), null);
        }
    });

    $offer = publicTicketOffersFor($brand, $event->getKey())[0];

    expect($offer->price)->toBe('19.00')->and($offer->currency)->toBe($brand->currency);
});

it('reads availability the way the ticket-stats block does', function (): void {
    $brand = $this->withBrand();
    $event = Event::factory()->published()->create();
    $forEvent = RegistrationType::factory()->forEvent($event->getKey());

    $open = $forEvent->create(['name' => 'Open']);
    $announced = $forEvent->salesWindow(start: now()->addWeek()->toDateTimeString())->create(['name' => 'Announced']);
    $full = $forEvent->create(['name' => 'Full']);
    Quota::factory()->withCapacity(10)->consumed(10)->create()->registrationTypes()->attach($full->id);
    Quota::factory()->withCapacity(10)->consumed(2)->create()->registrationTypes()->attach($open->id);
    Quota::factory()->withCapacity(10)->consumed(0)->create()->registrationTypes()->attach($announced->id);

    $offers = collect(publicTicketOffersFor($brand, $event->getKey()))->keyBy('name');

    expect($offers['Open']->availability)->toBe(TicketAvailability::OnSale)
        ->and($offers['Announced']->availability)->toBe(TicketAvailability::BeforeSale)
        ->and($offers['Announced']->salesStart?->isFuture())->toBeTrue()
        ->and($offers['Full']->availability)->toBe(TicketAvailability::SoldOut);
});

it('reads a type with no place to take as on sale from its window alone', function (): void {
    $brand = $this->withBrand();
    $event = Event::factory()->published()->create();
    RegistrationType::factory()->forEvent($event->getKey())->withGrants([])->create(['name' => 'Merch pass']);

    expect(publicTicketOffersFor($brand, $event->getKey())[0]->availability)->toBe(TicketAvailability::OnSale);
});
