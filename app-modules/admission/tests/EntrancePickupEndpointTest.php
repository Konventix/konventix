<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Commerce\Enums\AgeRestriction;
use Konventix\Commerce\Enums\FulfillmentStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Fulfillment\PickupHandover;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0087 point 6: the entrance app's pickup mode. A device at a checkpoint
 * that is a pickup point looks a pre-order up by its code and hands units of
 * it over through Platform's `PickupHandover` — bound by Commerce, whose real
 * binding these tests run against (its own rules are pinned in Commerce's
 * `PickupHandoverBindingTest`). Local helpers are prefixed `entrancePickup*`.
 */

/**
 * A device lane at a pickup point, and a paid pickup order of `$quantity`
 * units for the lane's event.
 *
 * @param  array<string, mixed>  $productAttributes
 * @return array{lane: array{device: EntranceDevice, checkpoint: Checkpoint, token: string, eventId: string}, order: Order, line: OrderLine, brand: Brand}
 */
function entrancePickupCounter(int $quantity = 6, array $productAttributes = [], bool $pickupPoint = true): array
{
    $brand = fulfillmentBrand();
    $lane = entranceTestLane();
    $lane['checkpoint']->forceFill(['hands_over_pickups' => $pickupPoint])->save();
    [$order, $line] = pickupCodePaidOrder($brand, User::factory()->create(['name' => 'Erika Musterfrau']), $quantity, eventId: $lane['eventId'], productAttributes: $productAttributes);

    return ['lane' => $lane, 'order' => $order, 'line' => $line, 'brand' => $brand];
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function entrancePickupBody(Order $order, OrderLine $line, int $quantity, array $extra = []): array
{
    return [
        'code' => (string) $order->pickup_code,
        'lines' => [[
            'order_line_id' => (string) $line->getKey(),
            'quantity' => $quantity,
            'handed_over' => $line->fresh()->handed_over_quantity,
        ]],
        ...$extra,
    ];
}

it('refuses the pickup mode without a device token', function (): void {
    $this->withBrand();

    $this->postJson('/api/entrance/pickups/lookup', ['code' => 'ABCD-EFGH'])->assertUnauthorized();
    $this->postJson('/api/entrance/pickups/hand-over', ['code' => 'ABCD-EFGH'])->assertUnauthorized();
});

it('refuses a device whose checkpoint is not a pickup point, before it looks at anything', function (): void {
    ['lane' => $lane, 'order' => $order, 'line' => $line] = entrancePickupCounter(pickupPoint: false);
    $headers = entranceTestHeaders($lane['token']);

    $this->postJson('/api/entrance/pickups/lookup', ['code' => $order->pickup_code], $headers)->assertForbidden();
    // Even a malformed body: the right comes before the input.
    $this->postJson('/api/entrance/pickups/hand-over', [], $headers)->assertForbidden();
    $this->postJson('/api/entrance/pickups/hand-over', entrancePickupBody($order, $line, 1), $headers)->assertForbidden();

    expect($line->fresh()->handed_over_quantity)->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'admission.entrance-pickup-lookup')->count())->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->count())->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'authorization.denied')->where('actor_id', 'admission:entrance-device')->count())->toBe(3);

    // Switched on, the same device may; switched off again, it may not.
    $lane['checkpoint']->forceFill(['hands_over_pickups' => true])->save();
    $this->postJson('/api/entrance/pickups/lookup', ['code' => $order->pickup_code], $headers)->assertOk();

    $lane['checkpoint']->forceFill(['hands_over_pickups' => false])->save();
    $this->postJson('/api/entrance/pickups/lookup', ['code' => $order->pickup_code], $headers)->assertForbidden();
});

it('says the pickup mode is not available when nothing binds the contract', function (): void {
    ['lane' => $lane, 'order' => $order, 'line' => $line] = entrancePickupCounter();
    app()->instance(PickupHandover::class, new PickupHandover([]));

    $this->postJson('/api/entrance/pickups/lookup', ['code' => $order->pickup_code], entranceTestHeaders($lane['token']))->assertStatus(503);
    $this->postJson('/api/entrance/pickups/hand-over', entrancePickupBody($order, $line, 1), entranceTestHeaders($lane['token']))->assertStatus(503);

    expect($line->fresh()->handed_over_quantity)->toBe(0);
});

it('looks an order up by its typed or scanned code, with no-store, and audits the lookup but never the code', function (): void {
    ['lane' => $lane, 'order' => $order, 'line' => $line, 'brand' => $brand] = entrancePickupCounter(6);
    $code = (string) $order->pickup_code;

    $response = $this->postJson('/api/entrance/pickups/lookup', [
        'code' => 'kvxp1.'.strtolower($code),
        'operator_label' => 'Kai, Infopoint',
    ], entranceTestHeaders($lane['token']))
        ->assertOk()
        ->assertJsonPath('order.pickupCode', $code)
        ->assertJsonPath('order.buyerName', 'Erika Musterfrau')
        ->assertJsonPath('order.open', true)
        ->assertJsonPath('order.minimumAge', null)
        ->assertJsonPath('order.lines.0.orderLineId', (string) $line->getKey())
        ->assertJsonPath('order.lines.0.leftQuantity', 6)
        ->assertJsonPath('order.lines.0.handedOverQuantity', 0)
        ->assertJsonStructure(['order' => ['pickupCode', 'orderReference', 'buyerName', 'ticketCheckedIn', 'open', 'minimumAge', 'lines' => [['orderLineId', 'label', 'quantity', 'handedOverQuantity', 'creditedQuantity', 'leftQuantity', 'prepared', 'minimumAge']]]]);

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        // The order's own id never reaches the device; the code is its key.
        ->and($response->getContent())->not->toContain((string) $order->getKey());

    $audit = AuditLogEntry::query()->where('action', 'admission.entrance-pickup-lookup')->sole();

    expect($audit->subject_id)->toBe($lane['device']->id)
        ->and($audit->brand_id)->toBe($brand->getKey())
        ->and($audit->actor_type)->toBe('system')
        ->and($audit->actor_id)->toBe('admission:entrance-device')
        ->and($audit->context)->toMatchArray([
            'device_id' => $lane['device']->id,
            'checkpoint_id' => $lane['checkpoint']->id,
            'event_id' => $lane['eventId'],
            'operator_label' => 'Kai, Infopoint',
            'found' => true,
        ])
        ->and(json_encode($audit->getAttributes(), JSON_THROW_ON_ERROR))->not->toContain($code)
        ->and(json_encode($audit->getAttributes(), JSON_THROW_ON_ERROR))->not->toContain(substr($code, 5));
});

it('answers one 404 for an unknown code, a code of another event or brand, and an unpaid order', function (): void {
    ['lane' => $lane, 'order' => $order, 'brand' => $brand] = entrancePickupCounter();
    [$elsewhere] = pickupCodePaidOrder($brand, User::factory()->create(), 2);
    $headers = entranceTestHeaders($lane['token']);

    $foreign = Order::factory()->make(['status' => 'paid', 'fulfillment_type' => 'pickup_at_event', 'event_id' => $lane['eventId']]);
    $foreign->brand_id = Brand::factory()->create()->getKey();
    $foreign->pickup_code = 'QQQQ-QQQQ';
    $foreign->paid_at = now();
    $foreign->save();

    foreach (['ZZZZ-ZZZZ', 'ABC', (string) $elsewhere->pickup_code, 'QQQQ-QQQQ', 'Erika Musterfrau'] as $code) {
        $this->postJson('/api/entrance/pickups/lookup', ['code' => $code], $headers)
            ->assertNotFound()
            ->assertJsonMissingPath('order');
    }

    $order->forceFill(['status' => 'refunded'])->save();

    $this->postJson('/api/entrance/pickups/lookup', ['code' => $order->pickup_code], $headers)->assertNotFound();

    expect(AuditLogEntry::query()->where('action', 'admission.entrance-pickup-lookup')->get()->every(fn (AuditLogEntry $entry): bool => $entry->context['found'] === false))->toBeTrue()
        ->and(AuditLogEntry::query()->where('action', 'admission.entrance-pickup-lookup')->count())->toBe(6);

    $this->postJson('/api/entrance/pickups/hand-over', [
        'code' => 'ZZZZ-ZZZZ',
        'lines' => [['order_line_id' => (string) Str::ulid(), 'quantity' => 1, 'handed_over' => 0]],
    ], $headers)->assertNotFound();
});

it('hands over part of an order from the device, the rest stays, and the last unit completes the line', function (): void {
    ['lane' => $lane, 'order' => $order, 'line' => $line] = entrancePickupCounter(6);
    $headers = entranceTestHeaders($lane['token']);

    $this->postJson('/api/entrance/pickups/hand-over', entrancePickupBody($order, $line, 2), $headers)
        ->assertOk()
        ->assertJsonPath('handedOver', true)
        ->assertJsonPath('refusal', null)
        ->assertJsonPath('units', 2)
        ->assertJsonPath('order.lines.0.leftQuantity', 4)
        ->assertJsonPath('order.open', true);

    expect($line->fresh()->fulfillment_status)->toBe(FulfillmentStatus::Prepared)
        ->and($line->fresh()->handed_over_quantity)->toBe(2);

    $this->postJson('/api/entrance/pickups/hand-over', entrancePickupBody($order, $line, 4), $headers)
        ->assertOk()
        ->assertJsonPath('handedOver', true)
        ->assertJsonPath('order.open', false);

    expect($line->fresh()->fulfillment_status)->toBe(FulfillmentStatus::HandedOver);
});

it('refuses an age-restricted line without the confirmation and hands it over with it', function (): void {
    ['lane' => $lane, 'order' => $order, 'line' => $line] = entrancePickupCounter(2, ['age_restriction' => AgeRestriction::From16]);
    $headers = entranceTestHeaders($lane['token']);

    $this->postJson('/api/entrance/pickups/lookup', ['code' => $order->pickup_code], $headers)
        ->assertOk()
        ->assertJsonPath('order.minimumAge', 16)
        ->assertJsonPath('order.lines.0.minimumAge', 16);

    $this->postJson('/api/entrance/pickups/hand-over', entrancePickupBody($order, $line, 2), $headers)
        ->assertOk()
        ->assertJsonPath('handedOver', false)
        ->assertJsonPath('refusal', 'age_not_confirmed')
        ->assertJsonPath('order.lines.0.leftQuantity', 2);

    $this->postJson('/api/entrance/pickups/hand-over', entrancePickupBody($order, $line, 2, ['age_confirmed' => false]), $headers)
        ->assertOk()
        ->assertJsonPath('refusal', 'age_not_confirmed');

    expect($line->fresh()->handed_over_quantity)->toBe(0);

    $this->postJson('/api/entrance/pickups/hand-over', entrancePickupBody($order, $line, 2, ['age_confirmed' => true]), $headers)
        ->assertOk()
        ->assertJsonPath('handedOver', true);

    expect(AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->sole()->context['age_confirmed'])->toBeTrue();
});

it('refuses the same handover sent twice cleanly, with the order as it stands, and gives nothing out twice', function (): void {
    ['lane' => $lane, 'order' => $order, 'line' => $line] = entrancePickupCounter(6);
    $headers = entranceTestHeaders($lane['token']);
    $body = entrancePickupBody($order, $line, 2);

    $this->postJson('/api/entrance/pickups/hand-over', $body, $headers)->assertOk()->assertJsonPath('handedOver', true);

    // The answer was lost and the tablet sends again — or a second tablet
    // sends what it saw at the same moment.
    $this->postJson('/api/entrance/pickups/hand-over', $body, $headers)
        ->assertOk()
        ->assertJsonPath('handedOver', false)
        ->assertJsonPath('refusal', 'changed')
        ->assertJsonPath('units', 0)
        ->assertJsonPath('order.lines.0.handedOverQuantity', 2)
        ->assertJsonPath('order.lines.0.leftQuantity', 4);

    expect($line->fresh()->handed_over_quantity)->toBe(2)
        ->and(AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->count())->toBe(1);

    // Everything handed over; a further try is refused, never a 500.
    $this->postJson('/api/entrance/pickups/hand-over', entrancePickupBody($order, $line, 4), $headers)->assertOk()->assertJsonPath('handedOver', true);
    $this->postJson('/api/entrance/pickups/hand-over', entrancePickupBody($order, $line, 1), $headers)
        ->assertOk()
        ->assertJsonPath('refusal', 'already_handed_over');
});

it('audits each handover with the device and its name tag the way a scan attributes it', function (): void {
    ['lane' => $lane, 'order' => $order, 'line' => $line, 'brand' => $brand] = entrancePickupCounter(6);
    $headers = entranceTestHeaders($lane['token']);
    $crew = ticketPerson();
    app(IssueCrewAdmission::class)->handle('asg-pickup-1', $lane['eventId'], $brand->getKey(), $crew->id, 'crew');

    $this->postJson('/api/entrance/pickups/hand-over', entrancePickupBody($order, $line, 1, ['operator_label' => 'Kai, Infopoint']), $headers)->assertOk();
    $this->postJson('/api/entrance/pickups/hand-over', entrancePickupBody($order, $line, 1, ['operator_user_id' => $crew->id]), $headers)->assertOk();
    // A forged id (not crew of this event) is dropped with its label.
    $this->postJson('/api/entrance/pickups/hand-over', entrancePickupBody($order, $line, 1, ['operator_user_id' => ticketPerson()->id, 'operator_label' => 'Forged']), $headers)->assertOk();

    $audits = AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->orderBy('occurred_at')->orderBy('id')->get();

    // Derivation: three handovers of one line, one row each. The free-text
    // tag leaves the device as the actor; the crew member is the actor; the
    // forged claim is dropped whole, so the device is the actor again.
    expect($audits)->toHaveCount(3)
        ->and($audits->pluck('context.via_id')->unique()->all())->toBe([$lane['device']->id])
        ->and($audits->pluck('context.via')->unique()->all())->toBe(['entrance_device'])
        ->and($audits[0]->actor_id)->toBe('admission:entrance-device')
        ->and($audits[0]->context['operator_label'])->toBe('Kai, Infopoint')
        ->and($audits[1]->actor_user_id)->toBe($crew->id)
        ->and($audits[1]->context['operator_label'])->toBeNull()
        ->and($audits[2]->actor_user_id)->toBeNull()
        ->and($audits[2]->actor_id)->toBe('admission:entrance-device')
        ->and($audits[2]->context['operator_user_id'])->toBeNull()
        ->and($audits[2]->context['operator_label'])->toBeNull()
        ->and($audits->every(fn (AuditLogEntry $entry): bool => $entry->context['handed_over_at'] !== null))->toBeTrue();
});

it('refuses a malformed handover as a validation error and writes nothing', function (): void {
    ['lane' => $lane, 'order' => $order, 'line' => $line] = entrancePickupCounter(3);
    $headers = entranceTestHeaders($lane['token']);

    $this->postJson('/api/entrance/pickups/lookup', [], $headers)->assertUnprocessable();
    $this->postJson('/api/entrance/pickups/hand-over', ['code' => $order->pickup_code, 'lines' => []], $headers)->assertUnprocessable();
    $this->postJson('/api/entrance/pickups/hand-over', ['code' => $order->pickup_code, 'lines' => [['order_line_id' => 'nope', 'quantity' => 1, 'handed_over' => 0]]], $headers)->assertUnprocessable();
    $this->postJson('/api/entrance/pickups/hand-over', ['code' => $order->pickup_code, 'lines' => [['order_line_id' => (string) $line->getKey(), 'quantity' => 0, 'handed_over' => 0]]], $headers)->assertUnprocessable();
    // The seen state is required: without it a retry could hand out twice.
    $this->postJson('/api/entrance/pickups/hand-over', ['code' => $order->pickup_code, 'lines' => [['order_line_id' => (string) $line->getKey(), 'quantity' => 1]]], $headers)->assertUnprocessable();

    expect($line->fresh()->handed_over_quantity)->toBe(0);
});

it('limits a device to sixty pickup calls a minute, lookups and handovers together', function (): void {
    ['lane' => $lane, 'order' => $order] = entrancePickupCounter(2);
    $other = entranceTestLane($lane['eventId']);
    $other['checkpoint']->forceFill(['hands_over_pickups' => true])->save();

    foreach (range(1, 60) as $n) {
        $this->postJson('/api/entrance/pickups/lookup', ['code' => $order->pickup_code], entranceTestHeaders($lane['token']))->assertOk();
    }

    $this->postJson('/api/entrance/pickups/lookup', ['code' => $order->pickup_code], entranceTestHeaders($lane['token']))->assertStatus(429);
    $this->postJson('/api/entrance/pickups/hand-over', ['code' => $order->pickup_code], entranceTestHeaders($lane['token']))->assertStatus(429);

    // Another device has its own budget.
    $this->postJson('/api/entrance/pickups/lookup', ['code' => $order->pickup_code], entranceTestHeaders($other['token']))->assertOk();
});
