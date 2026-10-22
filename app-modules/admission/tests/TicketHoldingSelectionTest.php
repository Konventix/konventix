<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Audience\AdmissionTicketHolding;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionLock;
use Konventix\Platform\Audience\TicketHolding;
use Konventix\Platform\Models\Brand;

/**
 * Admission's answer to Platform's `TicketHolding` (D-PLT-23, D-CMP-40,
 * ADR-0085): a non-revoked admission of the event held by the person, crew
 * included, and — when there are several — locked first, a registration's
 * before a crew badge, then the oldest. Helpers prefixed `holdingTest*`.
 */
function holdingTestTicket(string $eventId, string $holderUserId, array $overrides = []): Admission
{
    return Admission::factory()->assigned($holderUserId)->create(array_merge(['event_id' => $eventId], $overrides));
}

it('is what Platform\'s TicketHolding answers with', function (): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();
    $ticket = holdingTestTicket($eventId, $userId);

    $holding = app(TicketHolding::class);

    expect($holding->holds($userId, $eventId))->toBeTrue()
        ->and($holding->admissionIdFor($userId, $eventId))->toBe($ticket->id)
        ->and($holding->holds((string) Str::ulid(), $eventId))->toBeFalse()
        ->and($holding->admissionIdFor($userId, (string) Str::ulid()))->toBeNull();
});

it('counts the person\'s own ticket and their crew badge, and nothing they only bought, gave away or lost', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $buyer = (string) Str::ulid();
    $crew = (string) Str::ulid();
    $revokedHolder = (string) Str::ulid();
    $expiredHolder = (string) Str::ulid();

    // Bought, but nobody — or somebody else — holds it.
    Admission::factory()->create(['event_id' => $eventId, 'buyer_user_id' => $buyer, 'holder_user_id' => null]);
    holdingTestTicket($eventId, (string) Str::ulid(), ['buyer_user_id' => $buyer]);
    $badge = app(IssueCrewAdmission::class)->handle('asg-holding', $eventId, $brand->getKey(), $crew, 'crew');
    holdingTestTicket($eventId, $revokedHolder, ['state' => AdmissionState::Revoked]);
    holdingTestTicket($eventId, $expiredHolder, ['state' => AdmissionState::Expired]);

    $holding = new AdmissionTicketHolding;

    expect($holding->admissionIdFor($buyer, $eventId))->toBeNull()
        ->and($holding->admissionIdFor($crew, $eventId))->toBe($badge->id)
        ->and($holding->admissionIdFor($revokedHolder, $eventId))->toBeNull()
        ->and($holding->admissionIdFor($expiredHolder, $eventId))->toBeNull();
});

it('answers across brands without a resolved brand, as a listener asks', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();
    $ticket = holdingTestTicket($eventId, $userId);

    $this->withBrand(Brand::factory()->create());

    expect((new AdmissionTicketHolding)->admissionIdFor($userId, $eventId))->toBe($ticket->id)
        ->and($ticket->brand_id)->toBe($brand->getKey());
});

it('picks the oldest of several tickets, a registration\'s before a crew badge', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();

    $badge = app(IssueCrewAdmission::class)->handle('asg-oldest', $eventId, $brand->getKey(), $userId, 'crew');
    $badge->forceFill(['created_at' => now()->subDays(3)])->save();
    $newer = holdingTestTicket($eventId, $userId, ['created_at' => now()->subDay()]);
    $older = holdingTestTicket($eventId, $userId, ['created_at' => now()->subDays(2)]);

    expect((new AdmissionTicketHolding)->admissionIdFor($userId, $eventId))->toBe($older->id)
        ->and($newer->id)->not->toBe($older->id);

    $older->forceFill(['state' => AdmissionState::Revoked])->save();
    $newer->forceFill(['state' => AdmissionState::Revoked])->save();

    // With no registration ticket left the crew badge is the one.
    expect((new AdmissionTicketHolding)->admissionIdFor($userId, $eventId))->toBe($badge->id);
});

it('picks a ticket that is already locked, so the others stay free to hand on', function (): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();

    holdingTestTicket($eventId, $userId, ['created_at' => now()->subDays(2)]);
    $locked = holdingTestTicket($eventId, $userId, ['created_at' => now()->subDay()]);
    AdmissionLock::factory()->forAdmission($locked)->create();

    expect((new AdmissionTicketHolding)->admissionIdFor($userId, $eventId))->toBe($locked->id);
});
