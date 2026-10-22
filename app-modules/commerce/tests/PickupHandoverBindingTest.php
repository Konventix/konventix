<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Commerce\Actions\HandOverLines;
use Konventix\Commerce\Actions\MarkLinePrepared;
use Konventix\Commerce\Enums\AgeRestriction;
use Konventix\Commerce\Enums\FulfillmentStatus;
use Konventix\Commerce\Fulfillment\PickupCode;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Fulfillment\HandoverActor;
use Konventix\Platform\Fulfillment\PickupHandover;
use Konventix\Platform\Fulfillment\PickupHandoverRefusal;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0087 point 6: Commerce binds Platform's `PickupHandover` over the F5c
 * lookup and the F5b Action — the entrance app finds a paid pickup order by
 * its whole code at its own brand and event, and hands units of it over with
 * the device and its name tag in the audit. Local helpers are prefixed
 * `pickupBinding*`.
 */
function pickupBindingDevice(?string $operatorUserId = null, ?string $label = 'Kai, Infopoint'): HandoverActor
{
    return HandoverActor::entranceDevice('01JDEVICE0000000000000000A', 'admission:entrance-device', $operatorUserId, $label);
}

/** @return array<string, int> */
function pickupBindingSeen(OrderLine $line): array
{
    return [(string) $line->getKey() => $line->fresh()->handed_over_quantity];
}

it('is the binding the contract answers through', function (): void {
    expect(app(PickupHandover::class)->available())->toBeTrue();
});

it('finds an order by its whole code at its brand and event, and by nothing else', function (): void {
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create(['name' => 'Erika Musterfrau', 'email' => 'erika@example.test']);
    [$order, $line] = pickupCodePaidOrder($brand, $buyer, 6);
    [$elsewhere] = pickupCodePaidOrder($brand, User::factory()->create(), 2);
    $handover = app(PickupHandover::class);
    $code = (string) $order->pickup_code;

    foreach ([$code, strtolower($code), str_replace('-', ' ', $code), PickupCode::qrPayload($code), ' '.PickupCode::qrPayload(strtolower($code))] as $typed) {
        expect($handover->lookup($brand->getKey(), (string) $order->event_id, $typed)?->pickupCode)->toBe($code);
    }

    $view = $handover->lookup($brand->getKey(), (string) $order->event_id, $code);

    expect($view?->buyerName)->toBe('Erika Musterfrau')
        ->and($view?->open)->toBeTrue()
        ->and($view?->lines)->toHaveCount(1)
        ->and($view?->lines[0]->orderLineId)->toBe((string) $line->getKey())
        ->and($view?->lines[0]->leftQuantity)->toBe(6)
        ->and($view?->lines[0]->prepared)->toBeFalse()
        // The console's other keys are not a device's: half a code, the
        // reference, a name, an e-mail.
        ->and($handover->lookup($brand->getKey(), (string) $order->event_id, substr($code, 0, 4)))->toBeNull()
        ->and($handover->lookup($brand->getKey(), (string) $order->event_id, strtoupper(substr((string) $order->getKey(), -8))))->toBeNull()
        ->and($handover->lookup($brand->getKey(), (string) $order->event_id, 'Erika'))->toBeNull()
        ->and($handover->lookup($brand->getKey(), (string) $order->event_id, 'erika@example.test'))->toBeNull()
        // Another event's code at this event, this code at another event or brand.
        ->and($handover->lookup($brand->getKey(), (string) $order->event_id, (string) $elsewhere->pickup_code))->toBeNull()
        ->and($handover->lookup($brand->getKey(), (string) Str::ulid(), $code))->toBeNull()
        ->and($handover->lookup(Brand::factory()->create()->getKey(), (string) $order->event_id, $code))->toBeNull()
        ->and($handover->lookup($brand->getKey(), '', $code))->toBeNull();
});

it('finds no order that is not paid', function (): void {
    $brand = fulfillmentBrand();
    [$order] = pickupCodePaidOrder($brand, User::factory()->create(), 2);
    $code = (string) $order->pickup_code;

    $order->forceFill(['status' => 'refunded'])->save();

    expect(app(PickupHandover::class)->lookup($brand->getKey(), (string) $order->event_id, $code))->toBeNull();

    $result = app(PickupHandover::class)->handOver($brand->getKey(), (string) $order->event_id, $code, ['x' => 1], false, pickupBindingDevice());

    expect($result->handedOver)->toBeFalse()
        ->and($result->refusal)->toBe(PickupHandoverRefusal::NotFound)
        ->and($result->order)->toBeNull();
});

it('hands over part of a line from a device, the rest stays, and the last unit completes it', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = pickupCodePaidOrder($brand, User::factory()->create(), 6);
    app(MarkLinePrepared::class)->handle($line);
    $handover = app(PickupHandover::class);
    $code = (string) $order->pickup_code;
    $eventId = (string) $order->event_id;

    $first = $handover->handOver($brand->getKey(), $eventId, $code, [(string) $line->getKey() => 2], false, pickupBindingDevice(), pickupBindingSeen($line));

    expect($first->handedOver)->toBeTrue()
        ->and($first->units)->toBe(2)
        ->and($first->refusal)->toBeNull()
        ->and($first->order?->lines[0]->handedOverQuantity)->toBe(2)
        ->and($first->order?->lines[0]->leftQuantity)->toBe(4)
        ->and($first->order?->lines[0]->prepared)->toBeTrue()
        ->and($first->order?->open)->toBeTrue()
        ->and($line->fresh()->fulfillment_status)->toBe(FulfillmentStatus::Prepared);

    $last = $handover->handOver($brand->getKey(), $eventId, $code, [(string) $line->getKey() => 4], false, pickupBindingDevice(), pickupBindingSeen($line));

    expect($last->handedOver)->toBeTrue()
        ->and($last->order?->open)->toBeFalse()
        ->and($last->order?->lines[0]->leftQuantity)->toBe(0)
        ->and($line->fresh()->fulfillment_status)->toBe(FulfillmentStatus::HandedOver)
        ->and($line->fresh()->handed_over_quantity)->toBe(6);
});

it('refuses a repeated or concurrent handover built on a stale view, and gives nothing out twice', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = pickupCodePaidOrder($brand, User::factory()->create(), 6);
    $handover = app(PickupHandover::class);
    $code = (string) $order->pickup_code;
    $eventId = (string) $order->event_id;
    $seen = pickupBindingSeen($line);
    $request = fn () => $handover->handOver($brand->getKey(), $eventId, $code, [(string) $line->getKey() => 2], false, pickupBindingDevice(), $seen);

    expect($request()->handedOver)->toBeTrue();

    // The same request again — its first answer was lost, or a second tablet
    // opened the order at the same moment.
    $again = $request();

    expect($again->handedOver)->toBeFalse()
        ->and($again->refusal)->toBe(PickupHandoverRefusal::Changed)
        ->and($again->message)->toContain('changed in the meantime')
        // The truth comes back with the refusal.
        ->and($again->order?->lines[0]->handedOverQuantity)->toBe(2)
        ->and($line->fresh()->handed_over_quantity)->toBe(2)
        ->and(AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->count())->toBe(1);

    // Without the seen state for a chosen line the device cannot hand over either.
    expect($handover->handOver($brand->getKey(), $eventId, $code, [(string) $line->getKey() => 1], false, pickupBindingDevice(), [])->refusal)
        ->toBe(PickupHandoverRefusal::Changed);
});

it('refuses 16 and 18 goods without the age confirmation and hands them over with it (D-COM-33)', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = pickupCodePaidOrder($brand, User::factory()->create(), 4, productAttributes: ['age_restriction' => AgeRestriction::From18]);
    $handover = app(PickupHandover::class);
    $code = (string) $order->pickup_code;
    $eventId = (string) $order->event_id;

    expect($handover->lookup($brand->getKey(), $eventId, $code)?->minimumAge)->toBe(18);

    $refused = $handover->handOver($brand->getKey(), $eventId, $code, [(string) $line->getKey() => 4], false, pickupBindingDevice(), pickupBindingSeen($line));

    expect($refused->handedOver)->toBeFalse()
        ->and($refused->refusal)->toBe(PickupHandoverRefusal::AgeNotConfirmed)
        ->and($refused->message)->toContain('18')
        ->and($refused->order?->lines[0]->leftQuantity)->toBe(4)
        ->and($line->fresh()->handed_over_quantity)->toBe(0);

    $done = $handover->handOver($brand->getKey(), $eventId, $code, [(string) $line->getKey() => 4], true, pickupBindingDevice(), pickupBindingSeen($line));

    expect($done->handedOver)->toBeTrue()
        ->and(AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->sole()->context['age_confirmed'])->toBeTrue();
});

it('answers every refusal of the Action as a result with its code and the order as it stands', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = pickupCodePaidOrder($brand, User::factory()->create(), 3);
    [, $strangersLine] = pickupCodePaidOrder($brand, User::factory()->create(), 3, eventId: (string) $order->event_id);
    $handover = app(PickupHandover::class);
    $code = (string) $order->pickup_code;
    $eventId = (string) $order->event_id;
    $ask = fn (array $quantities, ?array $seen = null) => $handover->handOver($brand->getKey(), $eventId, $code, $quantities, false, pickupBindingDevice(), $seen);

    expect($ask([(string) $line->getKey() => 4], pickupBindingSeen($line))->refusal)->toBe(PickupHandoverRefusal::TooMany)
        ->and($ask([])->refusal)->toBe(PickupHandoverRefusal::NoLines)
        ->and($ask([(string) $strangersLine->getKey() => 1], pickupBindingSeen($strangersLine))->refusal)->toBe(PickupHandoverRefusal::NotOfOrder)
        ->and($ask([(string) $line->getKey() => 1], pickupBindingSeen($line))->order?->pickupCode)->toBe($code);

    // One unit left with the guest, a refund took the other two back: nothing
    // is left to give out, and what went out says so.
    CreditNoteLine::factory()->create(['order_line_id' => $line->getKey(), 'quantity' => 2]);

    $gone = $ask([(string) $line->getKey() => 1], pickupBindingSeen($line));

    expect($gone->refusal)->toBe(PickupHandoverRefusal::AlreadyHandedOver)
        ->and($gone->order?->open)->toBeFalse();

    // A refund that took the whole line back before anything went out.
    [$refunded, $refundedLine] = pickupCodePaidOrder($brand, User::factory()->create(), 2, eventId: $eventId);
    CreditNoteLine::factory()->create(['order_line_id' => $refundedLine->getKey(), 'quantity' => 2]);

    $nothing = $handover->handOver($brand->getKey(), $eventId, (string) $refunded->pickup_code, [(string) $refundedLine->getKey() => 1], false, pickupBindingDevice(), pickupBindingSeen($refundedLine));

    expect($nothing->refusal)->toBe(PickupHandoverRefusal::NothingLeft);

    $unknown = $handover->handOver($brand->getKey(), $eventId, 'ZZZZ-ZZZZ', [(string) $line->getKey() => 1], false, pickupBindingDevice());

    expect($unknown->refusal)->toBe(PickupHandoverRefusal::NotFound)
        ->and($unknown->order)->toBeNull();
});

it('audits each line handed over from a device with the device and its name tag, never the dispatching actor', function (): void {
    $brand = fulfillmentBrand();
    [$order, $line] = pickupCodePaidOrder($brand, User::factory()->create(), 5);
    $crew = User::factory()->create();
    $handover = app(PickupHandover::class);
    $code = (string) $order->pickup_code;
    $eventId = (string) $order->event_id;

    $handover->handOver($brand->getKey(), $eventId, $code, [(string) $line->getKey() => 2], false, pickupBindingDevice(null, 'Kai, Infopoint'), pickupBindingSeen($line));
    $handover->handOver($brand->getKey(), $eventId, $code, [(string) $line->getKey() => 3], false, pickupBindingDevice((string) $crew->getKey(), null), pickupBindingSeen($line));

    $audits = AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->where('subject_id', $order->getKey())->orderBy('occurred_at')->orderBy('id')->get();

    // Derivation: two calls, one line each, so two rows. The first carried a
    // free-text tag: the actor is the device's system actor and the tag is
    // context. The second named a person the caller vouched for: they are
    // the actor, as on an undone check-in.
    expect($audits)->toHaveCount(2)
        ->and($audits[0]->actor_type)->toBe('system')
        ->and($audits[0]->actor_id)->toBe('admission:entrance-device')
        ->and($audits[0]->actor_user_id)->toBeNull()
        ->and($audits[0]->brand_id)->toBe($brand->getKey())
        ->and($audits[0]->context)->toMatchArray([
            'order_line_id' => (string) $line->getKey(),
            'quantity' => 2,
            'completed' => false,
            'via' => 'entrance_device',
            'via_id' => '01JDEVICE0000000000000000A',
            'operator_user_id' => null,
            'operator_label' => 'Kai, Infopoint',
        ])
        ->and($audits[0]->context['handed_over_at'])->not->toBeNull()
        ->and($audits[1]->actor_type)->toBe('user')
        ->and($audits[1]->actor_user_id)->toBe((string) $crew->getKey())
        ->and($audits[1]->context['operator_user_id'])->toBe((string) $crew->getKey())
        ->and($audits[1]->context['completed'])->toBeTrue()
        // The code is a credential: it is never written into the trail.
        ->and(json_encode($audits->map->getAttributes()->all(), JSON_THROW_ON_ERROR))->not->toContain($code);
});

it('leaves a console handover attributed to the signed-in person', function (): void {
    $brand = fulfillmentBrand();
    $admin = pickupCodeActAs($brand);
    [$order, $line] = pickupCodePaidOrder($brand, User::factory()->create(), 2);

    app(ActionDispatcher::class)->dispatch(HandOverLines::class, Order::query()->findOrFail($order->getKey()), [(string) $line->getKey() => 1]);

    $audit = AuditLogEntry::query()->where('action', 'commerce.order-line.handed-over')->sole();

    expect($audit->actor_user_id)->toBe($admin->getKey())
        ->and($audit->context)->not->toHaveKey('via');
});
