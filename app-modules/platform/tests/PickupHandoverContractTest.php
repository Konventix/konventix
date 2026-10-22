<?php

declare(strict_types=1);

use Konventix\Platform\Fulfillment\HandoverActor;
use Konventix\Platform\Fulfillment\PickupHandover;
use Konventix\Platform\Fulfillment\PickupHandoverLineData;
use Konventix\Platform\Fulfillment\PickupHandoverProvider;
use Konventix\Platform\Fulfillment\PickupHandoverRefusal;
use Konventix\Platform\Fulfillment\PickupHandoverResultData;
use Konventix\Platform\Fulfillment\PickupHandoverViewData;

/**
 * ADR-0087 point 6: the entrance app hands pre-ordered goods over through
 * one Platform contract in `TicketHolding`'s shape — one tagged binding, and
 * with none it fails closed. Commerce's binding is pinned in its
 * `PickupHandoverBindingTest`, the device endpoints in Admission's
 * `EntrancePickupEndpointTest`. Local helpers are prefixed `pickupContract*`.
 */
function pickupContractView(): PickupHandoverViewData
{
    return new PickupHandoverViewData(
        pickupCode: 'ABCD-EFGH',
        orderReference: '7K3M9Q2X',
        buyerName: 'Erika Musterfrau',
        ticketCheckedIn: true,
        lines: [new PickupHandoverLineData('01LINE', 'Club Mate', 6, 2, 0, 4, true, null)],
        open: true,
        minimumAge: null,
    );
}

/**
 * A provider that records what it was asked and answers `$view`.
 *
 * @param  list<array<string, mixed>>  $calls
 */
function pickupContractProvider(?PickupHandoverViewData $view, array &$calls): PickupHandoverProvider
{
    return new class($view, $calls) implements PickupHandoverProvider
    {
        /** @param list<array<string, mixed>> $calls */
        public function __construct(private readonly ?PickupHandoverViewData $view, private array &$calls) {}

        public function lookup(string $brandId, string $eventId, string $code): ?PickupHandoverViewData
        {
            $this->calls[] = ['lookup', $brandId, $eventId, $code];

            return $this->view;
        }

        public function handOver(string $brandId, string $eventId, string $code, array $quantities, bool $ageConfirmed, HandoverActor $actor, ?array $expectedHandedOver = null): PickupHandoverResultData
        {
            $this->calls[] = ['handOver', $brandId, $eventId, $code, $quantities, $ageConfirmed, $actor->id, $expectedHandedOver];

            return PickupHandoverResultData::done(array_sum($quantities), $this->view);
        }
    };
}

function pickupContractActor(): HandoverActor
{
    return HandoverActor::entranceDevice('01DEVICE', 'admission:entrance-device', null, 'Kai');
}

it('fails closed when nothing is bound: nothing found, every handover refused as unavailable', function (): void {
    $handover = new PickupHandover([]);

    $result = $handover->handOver('brand', 'event', 'ABCD-EFGH', ['01LINE' => 1], false, pickupContractActor());

    expect($handover->available())->toBeFalse()
        ->and($handover->lookup('brand', 'event', 'ABCD-EFGH'))->toBeNull()
        ->and($result->handedOver)->toBeFalse()
        ->and($result->refusal)->toBe(PickupHandoverRefusal::Unavailable)
        ->and($result->units)->toBe(0)
        ->and($result->order)->toBeNull()
        ->and($result->message)->not->toBe('');
});

it('hands lookup and handover to the one binding, with everything it was given', function (): void {
    $calls = [];
    $handover = new PickupHandover([pickupContractProvider(pickupContractView(), $calls)]);

    $view = $handover->lookup('brand', 'event', 'abcd efgh');
    $result = $handover->handOver('brand', 'event', 'KVXP1.ABCD-EFGH', ['01LINE' => 2], true, pickupContractActor(), ['01LINE' => 2]);

    expect($handover->available())->toBeTrue()
        ->and($view?->pickupCode)->toBe('ABCD-EFGH')
        ->and($result->handedOver)->toBeTrue()
        ->and($result->units)->toBe(2)
        ->and($calls)->toBe([
            ['lookup', 'brand', 'event', 'abcd efgh'],
            ['handOver', 'brand', 'event', 'KVXP1.ABCD-EFGH', ['01LINE' => 2], true, '01DEVICE', ['01LINE' => 2]],
        ]);
});

it('asks only the first binding in tag order', function (): void {
    $first = [];
    $second = [];
    $handover = new PickupHandover([
        pickupContractProvider(null, $first),
        pickupContractProvider(pickupContractView(), $second),
    ]);

    expect($handover->lookup('brand', 'event', 'ABCD-EFGH'))->toBeNull()
        ->and($first)->toHaveCount(1)
        ->and($second)->toBe([]);
});

it('is bound per request and fails closed by default in a bare container', function (): void {
    $first = app(PickupHandover::class);

    expect(app(PickupHandover::class))->toBe($first);

    app()->forgetScopedInstances();

    expect(app(PickupHandover::class))->not->toBe($first)
        ->and(app(PickupHandover::class))->toBeInstanceOf(PickupHandover::class);
});

it('serialises the view and the result as the entrance app reads them', function (): void {
    $result = PickupHandoverResultData::refused(PickupHandoverRefusal::Changed, 'Changed meanwhile.', pickupContractView())->toArray();

    expect($result)->toMatchArray([
        'handedOver' => false,
        'refusal' => 'changed',
        'message' => 'Changed meanwhile.',
        'units' => 0,
    ])
        ->and($result['order']['lines'][0])->toBe([
            'orderLineId' => '01LINE',
            'label' => 'Club Mate',
            'quantity' => 6,
            'handedOverQuantity' => 2,
            'creditedQuantity' => 0,
            'leftQuantity' => 4,
            'prepared' => true,
            'minimumAge' => null,
        ])
        ->and($result['order']['buyerName'])->toBe('Erika Musterfrau');
});
