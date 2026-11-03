<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\BookPayment;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentMethod;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\EventStation;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\CheckoutRedirect;
use Konventix\Commerce\Settlement\ProvidesDeferredSettlement;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Commerce\Settlement\Stripe\StripeApi;
use Konventix\Commerce\Settlement\Stripe\StripeCheckoutSession;
use Konventix\Commerce\Settlement\Stripe\StripeSessionNotFoundException;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Models\Notice;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * Helpers that more than one file of this module's suite calls. Pest loads
 * every module's tests/Helpers.php from tests/Pest.php, so they exist in
 * every worker of a parallel run — a function declared inside a *Test.php
 * file exists only in the process that happened to load that file, and the
 * names stay process-global across all modules (.ai/rules/tests.md).
 */
final class CartCheckoutTestFakeStripe implements StripeApi
{
    /** @var list<array<string, mixed>> */
    public array $sessions = [];

    public function createCheckoutSession(array $params): StripeCheckoutSession
    {
        $this->sessions[] = $params;

        return new StripeCheckoutSession(id: 'cs_cart_'.count($this->sessions), url: 'https://checkout.stripe.test/cart-session');
    }

    /**
     * Nothing took this payment's money back (#235). Every fake here answers
     * the empty pair unless its own test says otherwise.
     *
     * @return array{disputes: list<array{id: string, status: string, amount: int, currency: string, reason: ?string, fee: ?int, created: ?int}>, refunds: list<array{id: string, amount: int, currency: string, reason: ?string, charge: ?string, created: ?int}>}
     */
    public function fetchPaymentIntentReversals(string $paymentIntentId): array
    {
        return ['disputes' => [], 'refunds' => []];
    }

    public function createRefund(array $params): string
    {
        return 're_test_fake';
    }

    /**
     * Unused here: only `commerce:reconcile-payments` (#71) reads a session
     * back, and this fake never drives it.
     *
     * @return array{status: string, payment_status: string, payment_intent: ?string, payment_intent_status: ?string}
     */
    public function fetchCheckoutSession(string $sessionId): array
    {
        return [
            'status' => 'open',
            'payment_status' => 'unpaid',
            'payment_intent' => null,
            'payment_intent_status' => null,
        ];
    }

    /** @var list<string> the sessions a superseding attempt ended (D-CHK-02) */
    public array $expiredSessions = [];

    public function expireCheckoutSession(string $sessionId): void
    {
        $this->expiredSessions[] = $sessionId;
    }
}

function cartCheckoutAccount(): SettlementAccount
{
    // A Stripe row is the brand's enablement flag; what makes it offered is
    // this instance holding a chargeable Stripe account — the secret key and
    // the signing secret both (ADR-0058 point 3, ADR-0039 point 2).
    config()->set('services.stripe.secret', 'sk_test_cart');
    config()->set('services.stripe.webhook_secret', 'whsec_cart');

    $account = SettlementAccount::factory()->create([
        'provider' => SettlementAccount::PROVIDER_STRIPE,
    ]);

    app()->instance(StripeApi::class, new CartCheckoutTestFakeStripe);

    return $account;
}

/**
 * The billing party `CartController::checkout()` builds from the payer's own
 * account (ADR-0048) — `PlaceOrderFromCart::handle()` needs one for every
 * checkout, direct-Action calls included. Address fields stay optional
 * (#4): most tests exercise a cart well under the small-amount threshold and
 * pass none at all, exactly as an ordinary shop checkout does.
 */
function cartCheckoutBillingParty(
    User $user,
    ?string $addressLine = null,
    ?string $postalCode = null,
    ?string $city = null,
    ?string $countryCode = null,
): BillingPartyData {
    return BillingPartyData::ofAccount($user->name, $user->email, $addressLine, $postalCode, $city, $countryCode);
}

/**
 * The return URL `CartController::checkout()` hands `PlaceOrderFromCart`
 * (bugfix round 2026-09-21, Task 3): a closure over the placed order, since
 * the order does not exist when the call is made. The controller's own
 * closure resolves `commerce.mine.show`; `CartCheckoutTest` pins that
 * through the controller, and every direct Action call uses this one.
 *
 * @return Closure(Order): string
 */
function cartCheckoutReturnUrl(): Closure
{
    return fn (Order $order): string => 'https://brand.test/my/orders/'.$order->getKey();
}

function orderMailsRecipient(string $brandId, ?string $locale = null): User
{
    $user = User::factory()->create();

    // Messaging's recipient read model has no factory of its own — rows
    // exist only through `ProjectRecipient`'s projection, so a test that
    // needs `SendMessage` to resolve an address emits the Identity event
    // instead (`Recipient`'s own docblock).
    event(new UserRegistered(
        userId: $user->id,
        brandId: $brandId,
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        locale: $locale ?? $user->locale,
        registeredAt: now()->toIso8601String(),
    ));

    return $user;
}

function paidInvoiceBrand(): Brand
{
    $brand = test()->withBrand();
    $brand->operator()->associate(Operator::factory()->create())->save();

    return $brand;
}

function productOf(Brand $brand, array $attributes = []): Product
{
    $product = Product::factory()->make($attributes);
    $product->brand_id = $brand->getKey();
    $product->save();

    return $product;
}

/**
 * The Stripe seam `commerce:reconcile-payments` (#71) is driven through —
 * `PaymentReconciliationTest` and `LegacyOrderTest` (#295) both bind it.
 */
final class ReconciliationTestStripeApi implements StripeApi
{
    /** @var list<array{sessionId: string, account: string}> */
    public array $sessionFetches = [];

    /** @var array{status: string, payment_status: string, payment_intent: ?string, payment_intent_status: ?string} */
    public array $session = [
        'status' => 'open',
        'payment_status' => 'unpaid',
        'payment_intent' => null,
        'payment_intent_status' => null,
    ];

    /**
     * Runs just before the fake answers — the seam a test uses to simulate a
     * webhook winning the race while the sweep was already asking.
     *
     * @var ?callable(): void
     */
    public $beforeAnswering = null;

    /**
     * Simulates Stripe's own "No such checkout.session" answer (#286):
     * `fetchCheckoutSession()` throws instead of returning `$session`, the
     * same terminal answer `SdkStripeApi` translates a real
     * `resource_missing` `InvalidRequestException` into.
     */
    public bool $sessionNotFound = false;

    public function createCheckoutSession(array $params): StripeCheckoutSession
    {
        return new StripeCheckoutSession(id: 'cs_unused', url: 'https://checkout.stripe.test/unused');
    }

    /**
     * What Stripe holds against the payment intent (#235). Empty unless a
     * test says otherwise, and every question is recorded so a test can
     * prove the sweep asks once per payment.
     *
     * @var array{disputes: list<array{id: string, status: string, amount: int, currency: string, reason: ?string, fee: ?int, created: ?int}>, refunds: list<array{id: string, amount: int, currency: string, reason: ?string, charge: ?string, created: ?int}>}
     */
    public array $reversals = ['disputes' => [], 'refunds' => []];

    /** @var list<string> */
    public array $reversalFetches = [];

    /**
     * @return array{disputes: list<array{id: string, status: string, amount: int, currency: string, reason: ?string, fee: ?int, created: ?int}>, refunds: list<array{id: string, amount: int, currency: string, reason: ?string, charge: ?string, created: ?int}>}
     */
    public function fetchPaymentIntentReversals(string $paymentIntentId): array
    {
        $this->reversalFetches[] = $paymentIntentId;

        return $this->reversals;
    }

    public function createRefund(array $params): string
    {
        return 're_test_fake';
    }

    /**
     * @return array{status: string, payment_status: string, payment_intent: ?string, payment_intent_status: ?string}
     */
    public function fetchCheckoutSession(string $sessionId): array
    {
        $this->sessionFetches[] = $sessionId;

        if ($this->beforeAnswering !== null) {
            ($this->beforeAnswering)();
        }

        if ($this->sessionNotFound) {
            throw StripeSessionNotFoundException::forSession($sessionId);
        }

        return $this->session;
    }

    public function expireCheckoutSession(string $sessionId): void {}
}

/**
 * An operator on `admin.commerce.test` and a console user holding the given
 * permissions (ADR-0029) — `OrderAdminTest` and `LegacyOrderTest` (#295).
 *
 * @param  list<string>  $permissions
 * @return array{0: Operator, 1: User}
 */
function commerceOperator(array $permissions = ['platform.access-admin', 'commerce.view-orders', 'commerce.book-manual-payment']): array
{
    // The brand TestCase::setUp() made already belongs to an operator, and the
    // instance runs as one (ADR-0001): the console admin is that operator's, or
    // the brand is a stranger's and the console Queries (ADR-0015 brand
    // isolation) would not see it.
    $operator = Operator::query()->first() ?? Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.commerce.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Operator Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

/**
 * A cart order whose lines settle the given kinds, in order — the shape
 * `PlaceOrderFromCart` writes (ADR-0047 point 4), for the deferred
 * settlement tests (ADR-0071). Brand from the ambient context.
 *
 * @param  list<string>  $kinds  `registration` or `product`, one line each
 */
function deferredCartOrder(array $kinds, OrderStatus $status = OrderStatus::Pending): Order
{
    $order = Order::factory()->settles('cart', (string) Str::ulid())->create([
        'status' => $status,
        'total_gross' => '59.50',
        'currency' => 'EUR',
    ]);

    foreach (array_values($kinds) as $index => $kind) {
        OrderLine::factory()->forOrder($order)->create([
            'position' => $index + 1,
            'settles_kind' => $kind,
            'settles_ref' => (string) Str::ulid(),
        ]);
    }

    return $order;
}

/**
 * A pending payment on a deferred provider, the row `StartDeferredSettlement`
 * writes: no `external_id`, the order's gross.
 */
function deferredPendingPayment(Order $order, string $provider = SettlementAccount::PROVIDER_BANK_TRANSFER, ?SettlementAccount $account = null): Payment
{
    return Payment::factory()->create([
        'order_id' => $order->id,
        'settlement_account_id' => $account?->id,
        'provider' => $provider,
        'status' => PaymentStatus::Pending,
        'external_id' => null,
        'amount' => $order->total_gross,
        'currency' => $order->currency,
    ]);
}

/**
 * A pending single-line order the bank transfer / on-site tests start a
 * deferred settlement on (ADR-0071, #358): a 19 % gross split into net and
 * tax, one "Wochenendticket" line, and an account-style billing party
 * without a postal address (so a gross above €250 is withheld, §33 UStDV).
 * Brand from the ambient context; `$payer` sets `payer_user_id` for the
 * mail and page tests.
 */
function deferredInvoiceOrder(
    string $gross = '119.00',
    ?User $payer = null,
    ?BillingPartyData $party = null,
    string $settlesType = 'registration',
): Order {
    $net = $gross === '119.00' ? '100.00' : bcdiv($gross, '1.19', 2);

    $factory = Order::factory();

    if ($payer !== null) {
        $factory = $factory->forPayer($payer->getKey());
    }

    $order = $factory->create([
        'settles_type' => $settlesType,
        'status' => OrderStatus::Pending,
        'total_net' => $net,
        'total_tax' => bcsub($gross, $net, 2),
        'total_gross' => $gross,
        'currency' => 'EUR',
        'billing_party' => $party ?? BillingPartyData::ofAccount('Erika Musterfrau', 'erika@musterfrau.example'),
    ]);

    OrderLine::factory()->forOrder($order)->create([
        'label' => 'Wochenendticket',
        'line_gross' => $gross,
    ]);

    return $order->fresh();
}

/**
 * The payer choosing a deferred provider, through the real adapter — the
 * path the checkout's `start` takes (ADR-0071 point 3).
 */
function deferredStart(string $provider, SettlementAccount $account, Order $order): CheckoutRedirect
{
    $adapter = app(SettlementAdapterRegistry::class)->forProvider($provider);

    if (! $adapter instanceof ProvidesDeferredSettlement) {
        throw new LogicException("Provider [{$provider}] does not settle deferred.");
    }

    return $adapter->startSettlement($account, $order);
}

/**
 * Dispatches `$action` as a signed-in person who holds no capability and
 * asserts the whole refusal (ADR-0015 "Denials"): `AuthorizationDenied`, and
 * an audited `authorization.denied` carrying the Action's class and
 * capability with the person as actor.
 */
function commerceAssertDenied(string $action, mixed ...$arguments): void
{
    $user = User::factory()->create();
    test()->actingAs($user);

    expect(fn () => app(ActionDispatcher::class)->dispatch($action, ...$arguments))->toThrow(AuthorizationDenied::class);

    $audit = DB::table('audit_log_entries')
        ->where('action', 'authorization.denied')
        ->where('actor_id', (string) $user->getKey())
        ->get()
        ->first(fn (object $row): bool => (json_decode((string) $row->context, true)['action'] ?? null) === $action);

    expect($audit)->not->toBeNull()
        ->and($audit->actor_type)->toBe('user')
        ->and(json_decode((string) $audit->context, true)['capability'])->toBe($action::capability()->value);
}

/**
 * Books the order's full gross by bank transfer through `BookPayment`
 * (#359), the way the old amount-less `BookManualPayment::handle($order)`
 * did — for tests that need an order paid by a booking, not for the
 * booking's own rules.
 */
function commerceBookPayment(Order $order, PaymentMethod $method = PaymentMethod::BankTransfer, ?string $amount = null): Order
{
    return app(BookPayment::class)->handle($order, $method, $amount ?? (string) $order->total_gross, now());
}

/**
 * The booking dialog's fields for an order (#359): by transfer, the full
 * gross, received today — what the console posts when nothing is edited.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function commerceBookingPayload(Order $order, array $overrides = []): array
{
    return [
        'method' => 'bank_transfer',
        'amount' => (string) $order->total_gross,
        'receivedOn' => now()->toDateString(),
        ...$overrides,
    ];
}

/** Shop budget fixtures, shared with CartBadgeMemoTest (names prefixed: Pest helpers are process-global). */
function shopBudgetProducts(Brand $brand, int $count): void
{
    Storage::fake('media');

    for ($i = 0; $i < $count; $i++) {
        $image = MediaItem::factory()->make();
        $image->brand_id = $brand->getKey();
        $image->save();

        $product = Product::factory()->published()->create(['image_media_id' => $image->getKey()]);
        ProductVariant::factory()->for($product, 'product')->withCapacity(10)->create();
    }
}

/**
 * A cart of `$lines` product lines, each a product of its own with a
 * picture, for a fresh member.
 */
function shopBudgetCart(Brand $brand, int $lines): User
{
    $user = User::factory()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    $before = ProductVariant::query()->pluck('id')->all();
    shopBudgetProducts($brand, $lines);

    foreach (ProductVariant::query()->whereKeyNot($before)->get() as $variant) {
        app(AddProductToCart::class)->handle($cart, $variant, 1);
    }

    return $user;
}

/**
 * A pending order of `$brand` waiting for its bank transfer (the dashboard's
 * attention items, #558): due on `$dueOn`, one pending `bank_transfer` payment.
 */
function commerceAwaitingBankTransferOrder(Brand $brand, string $dueOn): Order
{
    $order = Order::factory()->make([
        'status' => OrderStatus::Pending,
        'settlement_due_on' => $dueOn,
    ]);
    $order->brand_id = $brand->getKey();
    $order->save();

    $payment = Payment::factory()->make([
        'order_id' => $order->getKey(),
        'provider' => SettlementAccount::PROVIDER_BANK_TRANSFER,
        'status' => PaymentStatus::Pending,
        'external_id' => null,
        'amount' => $order->total_gross,
        'currency' => $order->currency,
    ]);
    $payment->brand_id = $brand->getKey();
    $payment->save();

    return $order;
}

/**
 * F5b (ADR-0087) fixtures, shared by the fulfillment test files — names
 * prefixed `fulfillment*` (Pest helpers are process-global). A brand with an
 * operator whose address is set, so `pickup` has somewhere to be collected.
 */
function fulfillmentBrand(): Brand
{
    $brand = test()->withBrand();
    $brand->operator()->associate(Operator::factory()->create([
        'legal_name' => 'SXLAN e.V.',
        'address_line' => 'Hauptstraße 1',
        'postal_code' => '24937',
        'city' => 'Flensburg',
    ]))->save();

    return $brand;
}

/**
 * A published product of the given fulfillment type with one variant of
 * twenty units; `pickup_at_event` products name `$eventId`.
 *
 * @param  array<string, mixed>  $attributes
 */
function fulfillmentVariant(FulfillmentType $type = FulfillmentType::None, ?string $eventId = null, array $attributes = []): ProductVariant
{
    $product = Product::factory()->published()->create([
        'name' => match ($type) {
            FulfillmentType::PickupAtEvent => 'Club Mate',
            FulfillmentType::Pickup => 'Hoodie',
            FulfillmentType::Shipping => 'Poster',
            FulfillmentType::None => 'Sticker',
        },
        'unit_amount_net' => '2.00',
        'fulfillment_type' => $type,
        'event_id' => $eventId,
        ...$attributes,
    ]);

    return ProductVariant::factory()->for($product, 'product')->withCapacity(20)->create();
}

/** The one offered pickup point of `$eventId`, as Commerce's read model holds it. */
function fulfillmentPickupPoint(string $eventId, string $name = 'Infopoint', array $attributes = []): EventStation
{
    return EventStation::factory()->forEvent($eventId)->create(['name' => $name, ...$attributes]);
}

/** A valid ticket (an assigned admission) of `$userId` to `$eventId` (D-CMP-40). */
function fulfillmentTicket(string $eventId, string $userId): Admission
{
    return Admission::factory()->assigned($userId)->create(['event_id' => $eventId]);
}

/** A `pickup_at_event` setup: the event, its pickup point, a buyer holding a ticket, a product. */
function fulfillmentPickupAtEvent(): array
{
    $eventId = (string) Str::ulid();
    $buyer = User::factory()->create();

    fulfillmentPickupPoint($eventId);
    $ticket = fulfillmentTicket($eventId, (string) $buyer->getKey());

    return [$eventId, $buyer, $ticket, fulfillmentVariant(FulfillmentType::PickupAtEvent, $eventId)];
}

/**
 * F5c (D-COM-22, D-COM-32) fixtures, shared by the pickup-code test files —
 * names prefixed `pickupCode*` (Pest helpers are process-global). A real cart
 * order of `$quantity` units of a pickup product, placed through
 * `PlaceOrderFromCart`: for `pickup_at_event` a ticket of `$payer`'s to
 * `$eventId` and the event's pickup point are created first (`$eventId` null
 * draws a fresh event). The order is pending; `commerceBookPayment()` pays it.
 *
 * @param  array<string, mixed>  $productAttributes
 */
function pickupCodeOrder(
    Brand $brand,
    User $payer,
    int $quantity = 6,
    FulfillmentType $type = FulfillmentType::PickupAtEvent,
    ?string $eventId = null,
    array $productAttributes = [],
): Order {
    $eventId ??= (string) Str::ulid();

    if ($type === FulfillmentType::PickupAtEvent) {
        if (! EventStation::withoutBrandScope()->where('event_id', $eventId)->exists()) {
            fulfillmentPickupPoint($eventId);
        }

        fulfillmentTicket($eventId, (string) $payer->getKey());
    }

    $variant = fulfillmentVariant($type, $type === FulfillmentType::PickupAtEvent ? $eventId : null, $productAttributes);
    $cart = app(OpenCart::class)->handle($brand->getKey(), $payer->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, $quantity);
    $account = SettlementAccount::query()->where('provider', SettlementAccount::PROVIDER_STRIPE)->first() ?? cartCheckoutAccount();
    app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($payer));

    return Order::query()->where('payer_user_id', $payer->getKey())->latest('created_at')->latest('id')->firstOrFail();
}

/**
 * A pickup order of `$payer` paid by a booking (so it holds its pickup code),
 * with its single goods line — see `pickupCodeOrder()`.
 *
 * @param  array<string, mixed>  $productAttributes
 * @return array{0: Order, 1: OrderLine}
 */
function pickupCodePaidOrder(
    Brand $brand,
    User $payer,
    int $quantity = 6,
    FulfillmentType $type = FulfillmentType::PickupAtEvent,
    ?string $eventId = null,
    array $productAttributes = [],
): array {
    $order = commerceBookPayment(pickupCodeOrder($brand, $payer, $quantity, $type, $eventId, $productAttributes))->fresh();

    return [$order, OrderLine::query()->where('order_id', $order->getKey())->where('settles_kind', 'product')->sole()];
}

/** A buyer the mail pipeline can address, speaking German. */
function pickupCodeBuyer(Brand $brand, string $locale = 'de'): User
{
    $buyer = orderMailsRecipient($brand->getKey(), $locale);
    $buyer->forceFill(['locale' => $locale])->save();

    return $buyer;
}

/**
 * A console user of `$brand`'s operator holding `$permissions`, signed in the
 * way a console request leaves the process: the operator's team on the
 * permission registrar and a resolved console scope (F5c's lookup tests;
 * `LineFulfillmentStatusTest` has the same shape under its own prefix).
 *
 * @param  list<string>  $permissions
 */
function pickupCodeActAs(Brand $brand, array $permissions = ['platform.access-admin', 'commerce.manage-products']): User
{
    $operator = $brand->operator ?? throw new LogicException('The brand needs an operator.');
    $operator->forceFill(['admin_host' => 'admin.'.$operator->getKey().'.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Infopoint '.Str::random(6), 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);
    $registrar->forgetCachedPermissions();

    test()->actingAs($admin->fresh());
    app(ConsoleScope::class)->resolve($operator, $admin);

    return $admin;
}

/*
|--------------------------------------------------------------------------
| Commerce notices on Messaging's chains (#649 AP5)
|--------------------------------------------------------------------------
|
| Every Commerce operations notice is raised through `RaiseNotice`; without
| an operator's own chain stage 1 is the operator's console admins at once
| and stage 2 the brand's `commerce.manage-products` holders after 240
| minutes (D-NTF-06). These helpers make the stage-1 person and read what
| was raised and sent.
|
*/

/**
 * A console admin of the brand's operator (`platform.access-admin` on the
 * operator team): stage 1 of every Commerce notice, with a Messaging
 * recipient row so the stage can mail them.
 *
 * `$locale` is the account's own language (`users.locale`), which is what
 * `SendMessage` renders a send in (`LocaleResolver::forUserId()`, ADR-0068
 * §5); the recipient row's copy alone decides nothing. Without one the
 * brand's language, then the operator's, then the app's speaks.
 */
function commerceNoticeAdmin(string $brandId, ?string $locale = null): User
{
    $operatorId = (string) Brand::query()->whereKey($brandId)->value('operator_id');

    PermissionModel::query()->firstOrCreate(['name' => 'platform.access-admin', 'guard_name' => 'web']);

    $role = Role::query()->firstOrCreate(['name' => 'Commerce notice admin', 'guard_name' => 'web', 'brand_id' => $operatorId]);
    $role->givePermissionTo(['platform.access-admin']);

    $user = orderMailsRecipient($brandId, $locale);

    if ($locale !== null) {
        $user->forceFill(['locale' => $locale])->save();
    }

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
        'brand_id' => $operatorId,
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $user;
}

/**
 * Somebody holding `$permissions` on the brand (a shop manager with
 * `commerce.manage-products`: stage 2 of the default chain), with a
 * recipient row.
 *
 * @param  list<string>  $permissions
 */
function commerceNoticeBrandHolder(string $brandId, array $permissions, string $roleName): User
{
    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => $roleName, 'guard_name' => 'web', 'brand_id' => $brandId]);
    $role->givePermissionTo($permissions);

    $user = orderMailsRecipient($brandId);

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
        'brand_id' => $brandId,
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $user;
}

/**
 * The notices Commerce raised, oldest first, optionally of one type.
 *
 * @return Collection<int, Notice>
 */
function commerceRaisedNotices(?string $type = null): Collection
{
    return Notice::query()
        ->when($type !== null, fn ($query) => $query->where('notice_type', $type))
        ->orderBy('created_at')
        ->orderBy('id')
        ->get()
        ->values();
}

/**
 * Who the queued `commerce.operations-notice` sends went to, under
 * `Queue::fake()`, each once.
 *
 * @return list<string>
 */
function commerceNoticeRecipients(): array
{
    return Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.operations-notice',
    )->pluck('message.recipientId')->unique()->values()->all();
}
