<?php

declare(strict_types=1);

use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Cart\ShopProductCache;
use Konventix\Commerce\Data\BankTransferMailData;
use Konventix\Commerce\Data\OrderConfirmationMailData;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Models\EventStation;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Templates\TemplateRenderer;
use Konventix\Platform\Models\Brand;

/**
 * F5b (D-COM-25, D-COM-28, D-COM-29, ADR-0087): the fulfillment is said
 * where the buyer reads it — the product editor sets it, the shop, the cart
 * and its confirmation step show it, and the order confirmation and the
 * order page name the pickup point or the operator's address. Local helpers
 * are prefixed `fulfillmentDisplay*`.
 */

/** Places a real cart order of one unit of `$variant` for `$buyer`. */
function fulfillmentDisplayOrder(Brand $brand, User $buyer, ProductVariant $variant): Order
{
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 1);
    // D-CHK-04: a hosted PSP checkout sends no confirmation at placement, so
    // the order goes through the local development checkout, which still does.
    $account = SettlementAccount::query()->where('provider', SettlementAccount::PROVIDER_NULL)->first()
        ?? SettlementAccount::factory()->create(['provider' => SettlementAccount::PROVIDER_NULL]);
    app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    return Order::query()->where('payer_user_id', $buyer->getKey())->latest('created_at')->firstOrFail();
}

/** The `commerce.order-confirmation` payload the placement queued. */
function fulfillmentDisplayConfirmation(): array
{
    $payload = null;

    Queue::assertPushedOn('messaging', SendQueuedMessage::class, function (SendQueuedMessage $job) use (&$payload): bool {
        if ($job->message->templateKey !== 'commerce.order-confirmation') {
            return false;
        }

        $payload = $job->message->payload->toArray();

        return true;
    });

    return $payload;
}

function fulfillmentDisplayRender(string $templateKey, OrderConfirmationMailData|BankTransferMailData $payload, string $locale = 'de'): string
{
    return app(TemplateRenderer::class)->render(new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: (string) Str::ulid(),
        recipientId: (string) Str::ulid(),
        recipientEmail: 'payer@example.test',
        recipientLocale: $locale,
        templateKey: $templateKey,
        payload: $payload,
        channel: Channel::Mail->value,
    ))->body;
}

function fulfillmentDisplayMail(string $type, ?string $point = null, ?string $address = null): OrderConfirmationMailData
{
    return new OrderConfirmationMailData(
        orderNumberShort: 'ABCD1234',
        recipientName: 'Erika',
        placedAt: '20.11.2026 10:00',
        lines: [['label' => 'Club Mate', 'quantity' => 6, 'lineGross' => '14.28']],
        totalGross: '14.28',
        currency: 'EUR',
        paid: true,
        reservationUntil: null,
        ordersUrl: 'https://brand.example.test/my/orders',
        orderUrl: 'https://brand.example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
        fulfillmentType: $type,
        pickupPointName: $point,
        pickupAddress: $address,
    );
}

it('names the pickup point in the order confirmation of goods collected at the event', function (): void {
    $brand = fulfillmentBrand();
    [$eventId, , , $variant] = fulfillmentPickupAtEvent();
    $payer = orderMailsRecipient($brand->getKey());
    fulfillmentTicket($eventId, (string) $payer->getKey());
    Queue::fake()->except(CallQueuedListener::class);

    fulfillmentDisplayOrder($brand, $payer, $variant);

    $payload = fulfillmentDisplayConfirmation();

    expect($payload['fulfillmentType'])->toBe('pickup_at_event')
        ->and($payload['pickupPointName'])->toBe('Infopoint')
        ->and($payload['pickupAddress'])->toBeNull();
});

it('names the operator\'s address in the order confirmation of goods collected there', function (): void {
    $brand = fulfillmentBrand();
    $payer = orderMailsRecipient($brand->getKey());
    Queue::fake()->except(CallQueuedListener::class);

    fulfillmentDisplayOrder($brand, $payer, fulfillmentVariant(FulfillmentType::Pickup));

    $payload = fulfillmentDisplayConfirmation();

    expect($payload['fulfillmentType'])->toBe('pickup')
        ->and($payload['pickupPointName'])->toBeNull()
        ->and($payload['pickupAddress'])->toBe('SXLAN e.V., Hauptstraße 1, 24937 Flensburg');
});

it('says nothing about collecting in the confirmation of an order without goods to collect', function (): void {
    $brand = fulfillmentBrand();
    $payer = orderMailsRecipient($brand->getKey());
    Queue::fake()->except(CallQueuedListener::class);

    fulfillmentDisplayOrder($brand, $payer, fulfillmentVariant(FulfillmentType::None));

    $payload = fulfillmentDisplayConfirmation();

    expect($payload['fulfillmentType'])->toBe('none')
        ->and($payload['pickupPointName'])->toBeNull()
        ->and($payload['pickupAddress'])->toBeNull();
});

it('writes the pickup into the confirmation mail in both languages', function (): void {
    fulfillmentBrand();

    $atEventDe = fulfillmentDisplayRender('commerce.order-confirmation', fulfillmentDisplayMail('pickup_at_event', 'Infopoint'));
    $atEventEn = fulfillmentDisplayRender('commerce.order-confirmation', fulfillmentDisplayMail('pickup_at_event', 'Infopoint'), 'en');
    $atOrganiserDe = fulfillmentDisplayRender('commerce.order-confirmation', fulfillmentDisplayMail('pickup', null, 'SXLAN e.V., Hauptstraße 1, 24937 Flensburg'));
    $noneDe = fulfillmentDisplayRender('commerce.order-confirmation', fulfillmentDisplayMail('none'));

    expect($atEventDe)->toContain('Abholung bei der Veranstaltung')
        ->and($atEventDe)->toContain('<strong>Infopoint</strong>')
        ->and($atEventDe)->toContain('verfällt')
        ->and($atEventDe)->not->toContain('@if')
        ->and($atEventEn)->toContain('Pickup at the event')
        ->and($atEventEn)->toContain('forfeited')
        ->and($atOrganiserDe)->toContain('Abholung beim Veranstalter')
        ->and($atOrganiserDe)->toContain('Hauptstraße 1, 24937 Flensburg')
        ->and($noneDe)->not->toContain('Abholung')
        ->and($noneDe)->not->toContain('@endif');
});

it('writes the pickup into the bank-transfer confirmation instead of the ticket sentence', function (): void {
    fulfillmentBrand();
    $mail = fn (string $type, ?string $point): BankTransferMailData => new BankTransferMailData(
        orderNumberShort: 'ABCD1234',
        recipientName: null,
        accountHolder: 'SXLAN e.V.',
        iban: 'DE89 3704 0044 0532 0130 00',
        bic: null,
        bankName: 'Commerzbank',
        amount: '14.28',
        currency: 'EUR',
        dueOn: null,
        purpose: 'KVX-ABCD1234',
        invoiceNumber: null,
        giroCodeAttached: false,
        orderUrl: 'https://brand.example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
        ordersUrl: 'https://brand.example.test/my/orders',
        fulfillmentType: $type,
        pickupPointName: $point,
    );

    $pickup = fulfillmentDisplayRender('commerce.order-confirmation-bank-transfer', $mail('pickup_at_event', 'Infopoint'));
    $ticket = fulfillmentDisplayRender('commerce.order-confirmation-bank-transfer', $mail('none', null));

    expect($pickup)->toContain('Abholstation')
        ->and($pickup)->toContain('Infopoint')
        ->and($pickup)->not->toContain('Dein Ticket bekommst du')
        ->and($ticket)->toContain('Dein Ticket bekommst du')
        ->and($ticket)->not->toContain('Abholung');
});

it('names the pickup point on the order page, as it is now', function (): void {
    $brand = fulfillmentBrand();
    [$eventId, $buyer, , $variant] = fulfillmentPickupAtEvent();
    $order = fulfillmentDisplayOrder($brand, $buyer, $variant);

    $this->actingAs($buyer)->get("/my/orders/{$order->getKey()}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('commerce/my/Show')
            ->where('order.fulfillment.type', 'pickup_at_event')
            ->where('order.fulfillment.pickupPointName', 'Infopoint'));

    // Renamed on the plan: the order follows its event's pickup point.
    EventStation::query()->where('event_id', $eventId)->update(['name' => 'Infopoint Halle 2']);

    $this->app->forgetScopedInstances();

    $this->actingAs($buyer)->get("/my/orders/{$order->getKey()}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.fulfillment.pickupPointName', 'Infopoint Halle 2'));
});

it('names the operator\'s address on the order page of a pickup there, and nothing for an order without goods to collect', function (): void {
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    $pickup = fulfillmentDisplayOrder($brand, $buyer, fulfillmentVariant(FulfillmentType::Pickup));

    $this->actingAs($buyer)->get("/my/orders/{$pickup->getKey()}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.fulfillment.type', 'pickup')
            ->where('order.fulfillment.pickupAddress', ['SXLAN e.V.', 'Hauptstraße 1', '24937 Flensburg']));

    $other = User::factory()->create();
    $none = fulfillmentDisplayOrder($brand, $other, fulfillmentVariant(FulfillmentType::None));
    $this->app->forgetScopedInstances();

    $this->actingAs($other)->get("/my/orders/{$none->getKey()}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('order.fulfillment', null));
});

it('shows the cart\'s pickup point and, once the ticket is gone, why it cannot be checked out', function (): void {
    $brand = fulfillmentBrand();
    [, $buyer, $ticket, $variant] = fulfillmentPickupAtEvent();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 1);

    $this->actingAs($buyer)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.fulfillment.type', 'pickup_at_event')
            ->where('cart.fulfillment.pickupPointName', 'Infopoint')
            ->where('cart.fulfillmentProblem', null));

    $ticket->forceFill(['state' => AdmissionState::Revoked])->save();
    $this->app->forgetScopedInstances();

    $this->actingAs($buyer)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.fulfillmentProblem', fn (string $problem): bool => str_contains($problem, 'ticket')));
});

it('names the pickup point on the confirmation step, before the binding button', function (): void {
    $brand = fulfillmentBrand();
    [, $buyer, , $variant] = fulfillmentPickupAtEvent();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 1);
    $account = cartCheckoutAccount();
    $this->actingAs($buyer)->post('/cart/choose', ['account' => $account->id])->assertRedirect('/cart/confirm');

    $this->actingAs($buyer)->get('/cart/confirm')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('cart/Confirm')
            ->where('summary.fulfillment.type', 'pickup_at_event')
            ->where('summary.fulfillment.pickupPointName', 'Infopoint'));
});

it('names the operator\'s address in the shop only where goods are collected there', function (): void {
    fulfillmentBrand();
    $hoodie = fulfillmentVariant(FulfillmentType::Pickup)->product;

    $this->get('/shop')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('products.0.fulfillmentType', 'pickup')
            ->where('pickupAddress', ['SXLAN e.V.', 'Hauptstraße 1', '24937 Flensburg']));

    $this->get('/shop/'.$hoodie->slug)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('pickupAddress', ['SXLAN e.V.', 'Hauptstraße 1', '24937 Flensburg']));

    $hoodie->forceFill(['fulfillment_type' => FulfillmentType::None])->save();
    ShopProductCache::bumpAfterCommit($hoodie->brand_id);

    $this->get('/shop')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('pickupAddress', []));
});

/** @return array<string, mixed> */
function fulfillmentDisplayPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Club Mate',
        'slug' => 'club-mate',
        'description' => null,
        'eventId' => null,
        'imageMediaId' => null,
        'taxClass' => 'standard',
        'unitAmountNet' => '2.00',
        'priceDisplay' => 'gross',
        'published' => true,
        'stockCapacity' => 10,
        'variants' => [],
    ], $overrides);
}

describe('the product editor', function (): void {
    beforeEach(function (): void {
        [$this->operator, $this->admin] = commerceOperator(['platform.access-admin', 'commerce.view-products', 'commerce.manage-products']);
        $this->brand = $this->withBrand(Brand::factory()->for($this->operator)->create());
        $this->product = Product::factory()->create(['name' => 'Club Mate', 'slug' => 'club-mate']);
        ProductVariant::factory()->for($this->product, 'product')->withCapacity(10)->create();
    });

    it('saves the fulfillment type', function (): void {
        // An event of the product's own brand (#597: `SaveProduct` refuses any other).
        $eventId = (string) Event::factory()->create(['brand_id' => $this->brand->getKey()])->getKey();

        $this->actingAs($this->admin)
            ->put("http://{$this->operator->admin_host}/admin/products/{$this->product->getKey()}", fulfillmentDisplayPayload([
                'fulfillmentType' => 'pickup_at_event',
                'eventId' => $eventId,
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        expect($this->product->fresh()->fulfillment_type)->toBe(FulfillmentType::PickupAtEvent)
            ->and($this->product->fresh()->event_id)->toBe($eventId);
    });

    it('refuses pickup at the event without an event', function (): void {
        $this->actingAs($this->admin)
            ->put("http://{$this->operator->admin_host}/admin/products/{$this->product->getKey()}", fulfillmentDisplayPayload([
                'fulfillmentType' => 'pickup_at_event',
            ]))
            ->assertSessionHasErrors('eventId');

        expect($this->product->fresh()->fulfillment_type)->toBe(FulfillmentType::None);
    });

    it('refuses shipping, which is not sold yet', function (): void {
        $this->actingAs($this->admin)
            ->put("http://{$this->operator->admin_host}/admin/products/{$this->product->getKey()}", fulfillmentDisplayPayload([
                'fulfillmentType' => 'shipping',
            ]))
            ->assertSessionHasErrors('fulfillmentType');

        expect($this->product->fresh()->fulfillment_type)->toBe(FulfillmentType::None);
    });

    it('offers every type, shipping disabled, and the operator\'s address', function (): void {
        $this->brand->operator()->associate($this->operator)->save();
        $this->operator->forceFill(['legal_name' => 'SXLAN e.V.', 'address_line' => 'Hauptstraße 1', 'postal_code' => '24937', 'city' => 'Flensburg'])->save();

        $this->actingAs($this->admin)
            ->get("http://{$this->operator->admin_host}/admin/products/{$this->product->getKey()}/edit")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('product.fulfillmentType', 'none')
                ->where('fulfillmentTypes', [
                    ['value' => 'none', 'selectable' => true],
                    ['value' => 'pickup_at_event', 'selectable' => true],
                    ['value' => 'pickup', 'selectable' => true],
                    ['value' => 'shipping', 'selectable' => false],
                ])
                ->where('pickupAddress', ['SXLAN e.V.', 'Hauptstraße 1', '24937 Flensburg']));
    });
});
