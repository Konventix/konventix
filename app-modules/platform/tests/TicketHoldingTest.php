<?php

declare(strict_types=1);

use Konventix\Platform\Audience\TicketHolding;
use Konventix\Platform\Audience\TicketHoldingContributor;

/**
 * D-PLT-23, ADR-0085: "holds a valid ticket for this event" is answered by
 * tagged contributors in `EventAudience`'s shape and fails closed with none.
 * Admission's own rule is pinned in its `TicketHoldingSelectionTest`.
 */
function ticketHoldingAnswering(?string $admissionId, int &$calls): TicketHoldingContributor
{
    return new class($admissionId, $calls) implements TicketHoldingContributor
    {
        public function __construct(private readonly ?string $admissionId, private int &$calls) {}

        public function admissionIdFor(string $userId, string $eventId): ?string
        {
            $this->calls++;

            return $this->admissionId;
        }
    };
}

it('fails closed when no contributor is bound', function (): void {
    $holding = new TicketHolding([]);

    expect($holding->holds('user', 'event'))->toBeFalse()
        ->and($holding->admissionIdFor('user', 'event'))->toBeNull();
});

it('answers with the first contributor that names an admission, in tag order', function (): void {
    $calls = 0;
    $holding = new TicketHolding([
        ticketHoldingAnswering(null, $calls),
        ticketHoldingAnswering('01ADMISSION', $calls),
        ticketHoldingAnswering('01OTHER', $calls),
    ]);

    expect($holding->admissionIdFor('user', 'event'))->toBe('01ADMISSION')
        ->and($holding->holds('user', 'event'))->toBeTrue()
        ->and($calls)->toBe(4);
});

it('asks again on every call, so a revocation in the same request is seen', function (): void {
    $calls = 0;
    $holding = new TicketHolding([ticketHoldingAnswering('01ADMISSION', $calls)]);

    $holding->holds('user', 'event');
    $holding->holds('user', 'event');

    expect($calls)->toBe(2);
});

it('is bound per request and resolves from the container', function (): void {
    $first = app(TicketHolding::class);

    expect(app(TicketHolding::class))->toBe($first);

    app()->forgetScopedInstances();

    expect(app(TicketHolding::class))->not->toBe($first)
        ->and(app(TicketHolding::class))->toBeInstanceOf(TicketHolding::class);
});
