<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\HandOverLines;
use Konventix\Commerce\Actions\MarkLinePrepared;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Enums\AgeRestriction;
use Konventix\Commerce\Enums\FulfillmentStatus;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Exceptions\HandoverRefusedException;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;
use Spatie\Permission\PermissionRegistrar;

/**
 * F5b (D-COM-24, D-COM-31, D-COM-33, ADR-0087 point 4): the goods lines of a
 * pickup order carry a status — paid when the order is paid, then prepared,
 * then handed over, partial handovers allowed — moved only by
 * `MarkLinePrepared` and `HandOverLines`, every move audited as the person
 * who made it, authorised with the shop's management capability. No screen
 * calls them yet (F5c, F5d). Local helpers are prefixed `lineStatus*`.
 */

/**
 * A paid pickup order: `$quantity` units of a goods line (with a deposit when
 * asked) bought by a ticket holder, booked by bank transfer.
 *
 * @return array{0: Order, 1: OrderLine}
 */
function lineStatusPaidOrder(Brand $brand, int $quantity = 6, ?AgeRestriction $age = null, bool $deposit = false): array
{
    [, $buyer, , $variant] = fulfillmentPickupAtEvent();

    $variant->product->forceFill([
        'age_restriction' => $age ?? AgeRestriction::None,
        'deposit_gross' => $deposit ? '0.25' : null,
    ])->save();

    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, ProductVariant::query()->findOrFail($variant->getKey()), $quantity);
    app(PlaceOrderFromCart::class)->handle($cart->fresh(), cartCheckoutAccount(), cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    $order = Order::query()->sole();
    commerceBookPayment($order);

    return [$order->fresh(), OrderLine::query()->where('order_id', $order->getKey())->where('settles_kind', 'product')->sole()];
}

/**
 * A console user of the brand's operator holding `$permissions`, signed in
 * the way a console request leaves the process: the operator's team on the
 * permission registrar and a resolved console scope.
 */
function lineStatusActAs(Brand $brand, array $permissions = ['platform.access-admin', 'commerce.manage-products']): User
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

function lineStatusMetrics(): string
{
    return (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());
}

it('makes the goods lines of a pickup order paid when the order is paid, and nothing else', function (): void {
    $brand = fulfillmentBrand();
    [$order, $goods] = lineStatusPaidOrder($brand, deposit: true);

    $deposit = OrderLine::query()->where('order_id', $order->getKey())->where('settles_kind', OrderLine::KIND_DEPOSIT)->sole();

    expect($order->status)->toBe(OrderStatus::Paid)
        ->and($goods->fulfillment_status)->toBe(FulfillmentStatus::Paid)
        ->and($goods->handed_over_quantity)->toBe(0)
        // The deposit is money, not goods.
        ->and($deposit->fulfillment_status)->toBeNull();
});

it('leaves the lines of an order without goods to collect without a status', function (): void {
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, fulfillmentVariant(FulfillmentType::None), 1);
    app(PlaceOrderFromCart::class)->handle($cart->fresh(), cartCheckoutAccount(), cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    commerceBookPayment(Order::query()->sole());

    expect(OrderLine::query()->sole()->fulfillment_status)->toBeNull();
});

it('leaves the lines of a pickup order that is not paid yet without a status', function (): void {
    $brand = fulfillmentBrand();
    [, $buyer, , $variant] = fulfillmentPickupAtEvent();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 1);
    app(PlaceOrderFromCart::class)->handle($cart->fresh(), cartCheckoutAccount(), cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    expect(OrderLine::query()->sole()->fulfillment_status)->toBeNull();
});

it('marks a paid line prepared, audited as the person who did it', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = lineStatusPaidOrder($brand);
    $admin = lineStatusActAs($brand);

    app(ActionDispatcher::class)->dispatch(MarkLinePrepared::class, $line);

    $line->refresh();
    $audit = AuditLogEntry::query()->where('action', 'commerce.order-line.prepared')->sole();

    expect($line->fulfillment_status)->toBe(FulfillmentStatus::Prepared)
        ->and($line->prepared_at)->not->toBeNull()
        ->and($audit->subject_id)->toBe($order->getKey())
        ->and($audit->brand_id)->toBe($brand->getKey())
        ->and($audit->actor_user_id)->toBe($admin->getKey())
        ->and($audit->context)->toMatchArray(['order_line_id' => $line->getKey(), 'quantity' => 6])
        ->and(lineStatusMetrics())->toContain('konventix_pickup_lines_total{brand="'.$brand->slug.'",outcome="prepared"} 1');
});

it('prepares a prepared line again without a second audit row', function (): void {
    $brand = fulfillmentBrand();
    [, $line] = lineStatusPaidOrder($brand);

    app(MarkLinePrepared::class)->handle($line);
    app(MarkLinePrepared::class)->handle($line);

    expect(AuditLogEntry::query()->where('action', 'commerce.order-line.prepared')->count())->toBe(1);
});

it('refuses to prepare a line that is not paid, has nothing to hand over or is already handed over', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = lineStatusPaidOrder($brand, quantity: 1, deposit: true);
    $deposit = OrderLine::query()->where('order_id', $order->getKey())->where('settles_kind', OrderLine::KIND_DEPOSIT)->sole();

    expect(fn () => app(MarkLinePrepared::class)->handle($deposit))->toThrow(HandoverRefusedException::class, 'nothing to prepare');

    app(HandOverLines::class)->handle($order, [$line->getKey() => 1]);
    expect(fn () => app(MarkLinePrepared::class)->handle($line->fresh()))->toThrow(HandoverRefusedException::class, 'already been handed over');

    $order->forceFill(['status' => OrderStatus::Refunded])->save();
    expect(fn () => app(MarkLinePrepared::class)->handle($line->fresh()))->toThrow(HandoverRefusedException::class, 'paid order');
});

it('hands over part of a line and later the rest, each handover audited', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = lineStatusPaidOrder($brand, quantity: 6);
    $admin = lineStatusActAs($brand);
    $dispatcher = app(ActionDispatcher::class);

    $dispatcher->dispatch(HandOverLines::class, $order, [$line->getKey() => 4]);

    $line->refresh();
    expect($line->fulfillment_status)->toBe(FulfillmentStatus::Prepared)
        ->and($line->handed_over_quantity)->toBe(4)
        // Handing over a line nobody marked prepared prepares it on the way.
        ->and($line->prepared_at)->not->toBeNull()
        ->and($line->handed_over_at)->not->toBeNull();

    $dispatcher->dispatch(HandOverLines::class, $order, [$line->getKey() => 2]);

    $line->refresh();
    $audits = AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->orderBy('created_at')->orderBy('id')->get();

    expect($line->fulfillment_status)->toBe(FulfillmentStatus::HandedOver)
        ->and($line->handed_over_quantity)->toBe(6)
        ->and($audits)->toHaveCount(2)
        ->and($audits->pluck('actor_user_id')->unique()->all())->toBe([$admin->getKey()])
        ->and($audits->map(fn (AuditLogEntry $entry): array => [$entry->context['quantity'], $entry->context['completed']])->all())
        ->toEqualCanonicalizing([[4, false], [2, true]])
        ->and(lineStatusMetrics())->toContain('outcome="partial"} 1')
        ->and(lineStatusMetrics())->toContain('outcome="handed_over"} 1');
});

it('refuses to hand over more than is left, and changes nothing', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = lineStatusPaidOrder($brand, quantity: 3);
    app(HandOverLines::class)->handle($order, [$line->getKey() => 2]);

    expect(fn () => app(HandOverLines::class)->handle($order, [$line->getKey() => 2]))
        ->toThrow(HandoverRefusedException::class, 'Only 1 of');

    expect($line->fresh()->handed_over_quantity)->toBe(2)
        ->and(AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->count())->toBe(1);
});

it('does not hand over units a refund credited back', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = lineStatusPaidOrder($brand, quantity: 6);
    CreditNoteLine::factory()->create(['order_line_id' => $line->getKey(), 'quantity' => 2]);

    expect(fn () => app(HandOverLines::class)->handle($order, [$line->getKey() => 5]))
        ->toThrow(HandoverRefusedException::class, 'Only 4 of');

    app(HandOverLines::class)->handle($order, [$line->getKey() => 4]);

    expect($line->fresh()->fulfillment_status)->toBe(FulfillmentStatus::HandedOver);
});

it('asks for the age confirmation when a line is age-restricted', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = lineStatusPaidOrder($brand, quantity: 2, age: AgeRestriction::From18);

    expect(fn () => app(HandOverLines::class)->handle($order, [$line->getKey() => 1]))
        ->toThrow(HandoverRefusedException::class, 'at least 18 years old');

    app(HandOverLines::class)->handle($order, [$line->getKey() => 1], ageConfirmed: true);

    expect($line->fresh()->handed_over_quantity)->toBe(1)
        ->and(AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->sole()->context['age_confirmed'])->toBeTrue();
});

it('refuses a handover of an order that is not paid, of no lines, and of a line of another order', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = lineStatusPaidOrder($brand, quantity: 2);
    $stranger = OrderLine::factory()->create();

    expect(fn () => app(HandOverLines::class)->handle($order, []))->toThrow(HandoverRefusedException::class)
        ->and(fn () => app(HandOverLines::class)->handle($order, [$line->getKey() => 0]))->toThrow(HandoverRefusedException::class)
        ->and(fn () => app(HandOverLines::class)->handle($order, [$line->getKey() => -1]))->toThrow(HandoverRefusedException::class)
        ->and(fn () => app(HandOverLines::class)->handle($order, [$stranger->getKey() => 1]))->toThrow(HandoverRefusedException::class, 'does not belong');

    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    expect(fn () => app(HandOverLines::class)->handle($order, [$line->getKey() => 1]))->toThrow(HandoverRefusedException::class, 'paid order');

    expect($line->fresh()->handed_over_quantity)->toBe(0);
});

it('denies both moves to a person without the shop\'s management capability', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = lineStatusPaidOrder($brand);

    commerceAssertDenied(MarkLinePrepared::class, $line);
    commerceAssertDenied(HandOverLines::class, $order, [$line->getKey() => 1]);

    expect($line->fresh()->fulfillment_status)->toBe(FulfillmentStatus::Paid);
});

it('denies a holder of order viewing only, and a manager of another operator\'s brands', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = lineStatusPaidOrder($brand);

    lineStatusActAs($brand, ['platform.access-admin', 'commerce.view-orders']);
    expect(fn () => app(ActionDispatcher::class)->dispatch(HandOverLines::class, $order, [$line->getKey() => 1]))
        ->toThrow(AuthorizationDenied::class);

    // A manager whose console scope does not reach this brand: the line
    // reads as not found, before any capability is asked (ADR-0015).
    $other = Brand::factory()->for(Operator::factory())->create();
    lineStatusActAs($other);
    expect(fn () => app(ActionDispatcher::class)->dispatch(MarkLinePrepared::class, $line))
        ->toThrow(ModelNotFoundException::class);

    expect($line->fresh()->fulfillment_status)->toBe(FulfillmentStatus::Paid);
});
