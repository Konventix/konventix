<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Blocks\BlockCompositionRenderer;
use Konventix\Platform\Blocks\BlockEditorContexts;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\LimitsCacheTtl;
use Konventix\Platform\Blocks\ProvidesEditorContext;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Platform\Blocks\ValidatesBlockComposition;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Enums\BlockEditorSurface;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\StaticPage;
use Konventix\Registration\Blocks\TicketStatsBlock;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Enums\SeatingMode;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Stats\PublicTicketStats;

/**
 * Registration's `ticket-stats` static-page block (D-REG-25, D-REG-26): how
 * many tickets of an event are sold and how many are left. The figures are
 * `Stats\PublicTicketStats`' — sold is the units of the active registrations,
 * never `quota.consumed`; the event sum counts each registration once and each
 * distinct quota once, a quota covering every selected type replacing the
 * narrower ones.
 *
 * The factories write registrations without touching a quota, so a test that
 * cares about the ledger sets `consumed` itself, the way the sale (or a block
 * or reservation of places) would have left it. Helpers are prefixed: Pest
 * helpers are process-global (.ai/rules/tests.md).
 *
 * @param  array<string, mixed>  $attributes
 */
function ticketStatsSummary(array $attributes = []): EventSummary
{
    return EventSummary::query()->create([
        'event_id' => (string) Str::ulid(),
        'name' => 'Wintercon',
        'slug' => 'wintercon-'.Str::lower(Str::random(6)),
        'visibility' => EventSummary::VISIBILITY_PUBLIC,
        'public_since' => Carbon::now()->subWeek(),
        ...$attributes,
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function ticketStatsType(EventSummary $summary, string $name, array $attributes = []): RegistrationType
{
    return RegistrationType::factory()->forEvent($summary->event_id)->create(['name' => $name, ...$attributes]);
}

/**
 * A quota of `$capacity` with `$consumed` units taken, drawn on by `$types`.
 *
 * @param  list<RegistrationType>  $types
 */
function ticketStatsQuota(int $capacity, int $consumed, array $types): Quota
{
    $quota = Quota::factory()->withCapacity($capacity)->consumed($consumed)->create();
    $quota->registrationTypes()->attach(array_map(static fn (RegistrationType $type): string => $type->id, $types));

    return $quota;
}

/**
 * @param  'submitted'|'approved'|'confirmed'|'cancelled'|'rejected'  $status
 */
function ticketStatsSell(RegistrationType $type, int $count, string $status = 'confirmed', int $quantity = 1): void
{
    $factory = Registration::factory()->forType($type)->quantity($quantity)->count($count);

    match ($status) {
        'approved' => $factory->approved()->create(),
        'confirmed' => $factory->confirmed()->create(),
        'cancelled' => $factory->cancelled()->create(),
        'rejected' => $factory->rejected()->create(),
        default => $factory->create(),
    };
}

/**
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function ticketStatsResolve(EventSummary $summary, array $data = []): array
{
    return (new TicketStatsBlock)->resolve([
        'eventId' => $summary->event_id,
        'mode' => 'event',
        'registrationTypeIds' => [],
        'display' => 'numbers',
        'fewLeftThreshold' => 10,
        'label' => null,
        ...$data,
    ]);
}

/**
 * The grants of a type, by what they hold (D-REG-33): `none` and `claim`
 * grant neither an admission nor a seat, so the type occupies nothing.
 *
 * @return list<GrantData>
 */
function ticketStatsGrants(string $case): array
{
    return match ($case) {
        'none' => [],
        'claim' => [new GrantData(kind: GrantKind::ResourceClaim, role: 'booth', quantity: 1)],
        'seat' => [new GrantData(kind: GrantKind::Seating, role: 'visitor', quantity: 1, resourceTypeIds: [(string) Str::ulid()], seatingMode: SeatingMode::Pick)],
        'admission and claim' => [
            new GrantData(kind: GrantKind::Admission, role: 'exhibitor', quantity: 2),
            new GrantData(kind: GrantKind::ResourceClaim, role: 'booth', quantity: 1),
        ],
        default => throw new InvalidArgumentException($case),
    };
}

/**
 * The figures of every row, keyed by name (the event sum by 'event').
 *
 * @param  array<string, mixed>  $props
 * @return array<string, array{sold: int|null, total: int|null, available: int|null, state: string}>
 */
function ticketStatsFigures(array $props): array
{
    $figures = [];

    foreach ($props['rows'] as $row) {
        $figures[$row['name'] ?? 'event'] = [
            'sold' => $row['sold'],
            'total' => $row['total'],
            'available' => $row['available'],
            'state' => $row['state'],
        ];
    }

    return $figures;
}

it('registers ticket-stats at boot as a viewer-independent block with an editor and editor options', function (): void {
    $this->withBrand();
    $registry = app(BlockRegistry::class);
    $block = $registry->all()['ticket-stats'] ?? null;

    expect($block)->toBeInstanceOf(TicketStatsBlock::class)
        ->and($block)->toBeInstanceOf(ResolvesBlockProps::class)
        ->and($block)->toBeInstanceOf(ViewerIndependent::class)
        ->and($block)->toBeInstanceOf(LimitsCacheTtl::class)
        ->and($block)->toBeInstanceOf(ProvidesEditorContext::class)
        ->and($block)->toBeInstanceOf(HasBlockEditor::class)
        ->and($block->module())->toBe('registration')
        ->and($block->component())->toBe('registration/blocks/TicketStatsBlock')
        ->and($block->editorComponent())->toBe('registration/blocks/editors/TicketStatsEditor')
        ->and($registry->editable())->toHaveKey('ticket-stats')
        ->and($block->defaultData())->toBe([
            'eventId' => '',
            'mode' => 'event',
            'registrationTypeIds' => [],
            'display' => 'numbers',
            'fewLeftThreshold' => 10,
            'label' => null,
        ]);
});

it('counts the units of active registrations as sold — cart holds in, cancelled and rejected out — and never quota consumed', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');

    // A cart hold is a Submitted registration; Submitted, Approved and
    // Confirmed hold a quota unit, Cancelled and Rejected released theirs.
    Registration::factory()->forType($weekend)->create(['cart_hold_expires_at' => now()->addMinutes(10)]);
    ticketStatsSell($weekend, 2, 'approved');
    ticketStatsSell($weekend, 1, 'confirmed');
    ticketStatsSell($weekend, 3, 'cancelled');
    ticketStatsSell($weekend, 2, 'rejected');
    // Another event's registration of the same brand never leaks in.
    $other = ticketStatsType(ticketStatsSummary(['name' => 'Summercon']), 'Summer');
    ticketStatsSell($other, 5);
    // Quota consumed also holds 3 blocked places and a waitlist offer: not sold.
    ticketStatsQuota(20, 4 + 3, [$weekend]);

    $figures = ticketStatsFigures(ticketStatsResolve($summary));

    expect($figures['event']['sold'])->toBe(4);
});

it('counts a registration of several tickets as that many units sold', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');
    ticketStatsSell($weekend, 2, 'confirmed', quantity: 3);
    ticketStatsSell($weekend, 1, 'submitted', quantity: 2);
    ticketStatsQuota(50, 8, [$weekend]);

    expect(ticketStatsFigures(ticketStatsResolve($summary))['event'])->toMatchArray(['sold' => 8, 'total' => 50, 'available' => 42]);
});

it('does not count blocked or reserved places as sold or as available, and takes them off the total', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');
    ticketStatsSell($weekend, 4);
    // Capacity 10: 4 sold, 3 places blocked or reserved for the organisation
    // (they consume a unit as a sale would, `AdjustQuotaOnPlaceSupplyChanged`).
    ticketStatsQuota(10, 7, [$weekend]);

    $row = ticketStatsFigures(ticketStatsResolve($summary, ['mode' => 'types', 'registrationTypeIds' => [$weekend->id]]))['Weekend'];

    // 4 sold + 3 available = 7 that can be sold at all; the 3 blocked ones are no ticket.
    expect($row)->toMatchArray(['sold' => 4, 'total' => 7, 'available' => 3, 'state' => 'few-left']);

    // And once the rest is sold, it reads "7 of 7 sold out", not "7 of 10".
    ticketStatsSell($weekend, 3);
    Quota::query()->update(['consumed' => 10]);
    $this->travel(31)->seconds();

    expect(ticketStatsFigures(ticketStatsResolve($summary, ['mode' => 'types', 'registrationTypeIds' => [$weekend->id]]))['Weekend'])
        ->toMatchArray(['sold' => 7, 'total' => 7, 'available' => 0, 'state' => 'sold-out']);
});

it('lists every selected type with the ceiling of its quotas — a shared quota is shared, not split', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $early = ticketStatsType($summary, 'Early Bird');
    $regular = ticketStatsType($summary, 'Regular');
    $vip = ticketStatsType($summary, 'VIP');
    ticketStatsSell($early, 5);
    ticketStatsSell($regular, 3);
    ticketStatsSell($vip, 1);
    // Early Bird and Regular share one pool of 20; Early Bird also has a cap of 6 of its own.
    ticketStatsQuota(20, 8, [$early, $regular]);
    ticketStatsQuota(6, 5, [$early]);
    ticketStatsQuota(2, 1, [$vip]);

    $figures = ticketStatsFigures(ticketStatsResolve($summary, [
        'mode' => 'types',
        'registrationTypeIds' => [$early->id, $regular->id, $vip->id],
    ]));

    expect($figures)->toBe([
        // The tightest quota decides: Early Bird's own cap of 6 (1 left) beats the shared pool (12 left).
        'Early Bird' => ['sold' => 5, 'total' => 6, 'available' => 1, 'state' => 'few-left'],
        'Regular' => ['sold' => 3, 'total' => 20, 'available' => 12, 'state' => 'on-sale'],
        'VIP' => ['sold' => 1, 'total' => 2, 'available' => 1, 'state' => 'few-left'],
    ]);
});

it('sums the event once: each registration once, each distinct quota once, the event capacity replacing the narrower ones', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $early = ticketStatsType($summary, 'Early Bird');
    $regular = ticketStatsType($summary, 'Regular');
    $crew = ticketStatsType($summary, 'Crew', ['visibility' => RegistrationVisibility::InviteOnly]);
    ticketStatsSell($early, 4);
    ticketStatsSell($regular, 3);
    ticketStatsSell($crew, 2, 'submitted');
    // The event's capacity covers every type; Early Bird has a narrower cap
    // of its own, and the sum must not add it on top of the event capacity.
    ticketStatsQuota(100, 9, [$early, $regular, $crew]);
    ticketStatsQuota(10, 4, [$early]);

    $figures = ticketStatsFigures(ticketStatsResolve($summary));

    expect($figures)->toBe(['event' => ['sold' => 9, 'total' => 100, 'available' => 91, 'state' => 'on-sale']]);
});

it('adds the distinct quotas when none covers every selected type', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $hall = ticketStatsType($summary, 'Hall');
    $balcony = ticketStatsType($summary, 'Balcony');
    ticketStatsSell($hall, 6);
    ticketStatsSell($balcony, 2);
    ticketStatsQuota(10, 6, [$hall]);
    ticketStatsQuota(20, 2, [$balcony]);

    expect(ticketStatsFigures(ticketStatsResolve($summary)))->toBe([
        'event' => ['sold' => 8, 'total' => 30, 'available' => 22, 'state' => 'on-sale'],
    ]);
});

it('counts a quota that two selected types share once, and one that only covers part of the selection with the rest', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $a = ticketStatsType($summary, 'A');
    $b = ticketStatsType($summary, 'B');
    $c = ticketStatsType($summary, 'C');
    ticketStatsSell($a, 2);
    ticketStatsSell($b, 2);
    ticketStatsSell($c, 1);
    // A and B share a pool of 10; C has 5 of its own. No quota covers all three.
    ticketStatsQuota(10, 4, [$a, $b]);
    ticketStatsQuota(5, 1, [$c]);

    expect(ticketStatsFigures(ticketStatsResolve($summary))['event'])->toMatchArray(['sold' => 5, 'total' => 15, 'available' => 10]);
    // The same pair on its own is covered by the shared quota, whatever else it draws on.
    expect(ticketStatsFigures(ticketStatsResolve($summary, ['registrationTypeIds' => [$a->id, $b->id]]))['event'])->toMatchArray(['sold' => 4, 'total' => 10, 'available' => 6]);
});

it('restricts the event sum to the selected types', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $a = ticketStatsType($summary, 'A');
    $b = ticketStatsType($summary, 'B');
    ticketStatsSell($a, 2);
    ticketStatsSell($b, 7);
    ticketStatsQuota(10, 2, [$a]);
    ticketStatsQuota(30, 7, [$b]);

    expect(ticketStatsFigures(ticketStatsResolve($summary, ['registrationTypeIds' => [$b->id]]))['event'])
        ->toMatchArray(['sold' => 7, 'total' => 30, 'available' => 23]);
});

it('has no total and nothing left to count down when a selected type draws on no quota', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $capped = ticketStatsType($summary, 'Capped');
    $open = ticketStatsType($summary, 'Open');
    ticketStatsSell($capped, 1);
    ticketStatsSell($open, 4);
    ticketStatsQuota(5, 1, [$capped]);

    $sum = ticketStatsFigures(ticketStatsResolve($summary))['event'];
    $rows = ticketStatsFigures(ticketStatsResolve($summary, ['mode' => 'types', 'registrationTypeIds' => [$capped->id, $open->id]]));

    expect($sum)->toBe(['sold' => 5, 'total' => null, 'available' => null, 'state' => 'on-sale'])
        ->and($rows['Capped'])->toMatchArray(['total' => 5, 'available' => 4])
        ->and($rows['Open'])->toBe(['sold' => 4, 'total' => null, 'available' => null, 'state' => 'on-sale']);
});

it('leaves a type that grants neither an admission nor a seat out of the event sum — its missing quota takes no ceiling away', function (string $case): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');
    // The prod case (SX31): an invite-only "test" type whose sale ended, no grants, one approved registration, no quota.
    $test = ticketStatsType($summary, 'Test', [
        'grants' => ticketStatsGrants($case),
        'visibility' => RegistrationVisibility::InviteOnly,
        'sales_end' => Carbon::now()->subDay(),
    ]);
    ticketStatsSell($weekend, 5);
    ticketStatsSell($test, 1, 'approved');
    ticketStatsQuota(100, 5, [$weekend]);

    $sum = ticketStatsFigures(ticketStatsResolve($summary))['event'];
    $rows = ticketStatsFigures(ticketStatsResolve($summary, ['mode' => 'types', 'registrationTypeIds' => [$weekend->id, $test->id]]));

    // The ceiling of the remaining types, and not the one sold unit of the grantless type.
    expect($sum)->toBe(['sold' => 5, 'total' => 100, 'available' => 95, 'state' => 'on-sale'])
        ->and(array_keys($rows))->toBe(['Weekend']);
})->with([
    'no grants at all' => ['none'],
    'a resource claim only' => ['claim'],
]);

it('does not let a type that takes no place add its quota, its sale window or its state to the sum', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend', ['sales_end' => Carbon::now()->subDay()]);
    // On sale and drawing on a small quota of its own, but it occupies nothing.
    $booth = ticketStatsType($summary, 'Booth', ['grants' => ticketStatsGrants('claim')]);
    ticketStatsSell($weekend, 5);
    ticketStatsSell($booth, 2);
    ticketStatsQuota(100, 5, [$weekend]);
    ticketStatsQuota(2, 2, [$booth]);

    // 100, not 102; and the sale of the weekend is over: the open booth sale does not keep the sum "on sale".
    expect(ticketStatsFigures(ticketStatsResolve($summary))['event'])
        ->toBe(['sold' => 5, 'total' => 100, 'available' => 95, 'state' => 'after-sale']);
});

it('still has no ceiling when a type that grants an admission or a seat draws on no quota', function (string $case): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $capped = ticketStatsType($summary, 'Capped');
    $open = ticketStatsType($summary, 'Open', ['grants' => ticketStatsGrants($case)]);
    $test = ticketStatsType($summary, 'Test', ['grants' => ticketStatsGrants('none')]);
    ticketStatsSell($capped, 2);
    ticketStatsSell($open, 3);
    ticketStatsSell($test, 4);
    ticketStatsQuota(10, 2, [$capped]);

    expect(ticketStatsFigures(ticketStatsResolve($summary))['event'])
        ->toBe(['sold' => 5, 'total' => null, 'available' => null, 'state' => 'on-sale']);
})->with([
    'an admission' => ['admission and claim'],
    'a seat without an admission' => ['seat'],
]);

it('shows nothing for a selection of only types that take no place, and leaves them out of a mixed one', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');
    $test = ticketStatsType($summary, 'Test', ['grants' => ticketStatsGrants('none')]);
    $booth = ticketStatsType($summary, 'Booth', ['grants' => ticketStatsGrants('claim')]);
    ticketStatsSell($weekend, 3);
    ticketStatsSell($test, 1);
    ticketStatsQuota(20, 3, [$weekend]);

    $notFound = ['found' => false, 'heading' => null, 'display' => 'numbers', 'rows' => []];

    expect(ticketStatsResolve($summary, ['registrationTypeIds' => [$test->id, $booth->id]]))->toBe($notFound)
        ->and(ticketStatsResolve($summary, ['mode' => 'types', 'registrationTypeIds' => [$test->id]]))->toBe($notFound)
        ->and(ticketStatsResolve($summary, ['mode' => 'types', 'display' => 'status', 'registrationTypeIds' => [$test->id, $booth->id]]))->toBe($notFound)
        ->and(ticketStatsFigures(ticketStatsResolve($summary, ['registrationTypeIds' => [$test->id, $weekend->id]]))['event'])
        ->toBe(['sold' => 3, 'total' => 20, 'available' => 17, 'state' => 'on-sale']);
});

it('shows nothing for an event whose types all take no place', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $test = ticketStatsType($summary, 'Test', ['grants' => ticketStatsGrants('none')]);
    ticketStatsSell($test, 2);

    expect(ticketStatsResolve($summary))->toBe(['found' => false, 'heading' => null, 'display' => 'numbers', 'rows' => []]);
});

it('counts a type again once it is granted an admission — the grants are read when the snapshot is computed', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');
    $test = ticketStatsType($summary, 'Test', ['grants' => ticketStatsGrants('none')]);
    ticketStatsSell($weekend, 5);
    ticketStatsSell($test, 1);
    ticketStatsQuota(100, 5, [$weekend]);

    expect(ticketStatsFigures(ticketStatsResolve($summary))['event'])->toMatchArray(['sold' => 5, 'total' => 100]);

    // A write to a type moves the event's cache scope (`InvalidateShopOffers`), so no TTL wait.
    $test->update(['grants' => ticketStatsGrants('seat')]);

    expect(ticketStatsFigures(ticketStatsResolve($summary))['event'])->toMatchArray(['sold' => 6, 'total' => null, 'available' => null]);
});

it('says sold out when nothing is left, and only a few left at or below the threshold', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');
    ticketStatsSell($weekend, 5);
    ticketStatsQuota(20, 5, [$weekend]);

    $state = fn (int $threshold): string => ticketStatsResolve($summary, ['fewLeftThreshold' => $threshold])['rows'][0]['state'];

    // 15 left of 20; the threshold counts for no more than half the places (#706).
    expect($state(0))->toBe('on-sale')
        ->and($state(9))->toBe('on-sale')
        ->and($state(10))->toBe('on-sale')
        ->and($state(50))->toBe('on-sale');

    ticketStatsSell($weekend, 7);
    Quota::query()->update(['consumed' => 12]);
    $this->travel(31)->seconds();

    // 8 left: within the bound of 10, so the organisation's higher setting speaks.
    expect($state(8))->toBe('few-left')
        ->and($state(50))->toBe('few-left')
        ->and($state(7))->toBe('on-sale');

    ticketStatsSell($weekend, 8);
    Quota::query()->update(['consumed' => 20]);
    $this->travel(31)->seconds();

    expect($state(0))->toBe('sold-out')->and($state(15))->toBe('sold-out');
});

it('never says only a few left from the first ticket on, however high the threshold is set (#706)', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');
    ticketStatsSell($weekend, 1);
    ticketStatsQuota(20, 1, [$weekend]);

    expect(ticketStatsResolve($summary, ['fewLeftThreshold' => 100000])['rows'][0]['state'])->toBe('on-sale');
});

it('says in carts, not sold out, when only open cart holds fill the quota — and sold out once they are paid (#706)', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');
    ticketStatsSell($weekend, 8);
    Registration::factory()->forType($weekend)->quantity(1)->count(2)->create([
        'payment_status' => PaymentStatus::Pending,
        'cart_hold_expires_at' => now()->addMinutes(10),
    ]);
    $quota = ticketStatsQuota(10, 10, [$weekend]);

    $row = fn (): array => ticketStatsResolve($summary)['rows'][0];

    expect($row()['state'])->toBe('in-carts')
        // No hold count leaves the class: the sold figure is what it always was.
        ->and($row()['sold'])->toBe(10)
        ->and($row()['available'])->toBe(0);

    // The status-only block carries the state and nothing else.
    expect(ticketStatsResolve($summary, ['display' => 'status'])['rows'][0])
        ->toMatchArray(['state' => 'in-carts', 'sold' => null, 'available' => null]);

    // The holds are paid: the same ten units are now sold, for good.
    Registration::query()->where('payment_status', PaymentStatus::Pending)->update(['payment_status' => PaymentStatus::Paid]);
    $this->travel(31)->seconds();

    expect($row()['state'])->toBe('sold-out');

    // A lapsed hold that is still unpaid is no hold either.
    Registration::query()->where('payment_status', PaymentStatus::Paid)->update(['payment_status' => PaymentStatus::Pending, 'cart_hold_expires_at' => now()->subMinute()]);
    $this->travel(31)->seconds();

    expect($row()['state'])->toBe('sold-out');
    expect($quota->fresh()->consumed)->toBe(10);
});

it('announces a sale that has not started, names a sale that ended, and still says sold out after the end', function (): void {
    $this->freezeTime();
    $this->withBrand();
    $summary = ticketStatsSummary();
    $future = ticketStatsType($summary, 'Future', ['sales_start' => now()->addDays(2)]);
    $later = ticketStatsType($summary, 'Later', ['sales_start' => now()->addDays(9)]);
    $over = ticketStatsType($summary, 'Over', ['sales_start' => now()->subDays(9), 'sales_end' => now()->subDay()]);
    $full = ticketStatsType($summary, 'Full', ['sales_start' => now()->subDays(9), 'sales_end' => now()->subDay()]);
    $live = ticketStatsType($summary, 'Live');
    ticketStatsQuota(5, 5, [$full]);

    $all = ticketStatsResolve($summary, ['mode' => 'types', 'registrationTypeIds' => [$future->id, $later->id, $over->id, $full->id, $live->id]]);
    $rows = collect($all['rows'])->keyBy('name');

    expect($rows['Future']['state'])->toBe('before-sale')
        ->and($rows['Future']['salesStart'])->toBe(now()->addDays(2)->toIso8601String())
        ->and($rows['Later']['state'])->toBe('before-sale')
        ->and($rows['Over']['state'])->toBe('after-sale')
        ->and($rows['Over']['salesStart'])->toBeNull()
        ->and($rows['Full']['state'])->toBe('sold-out')
        ->and($rows['Live']['state'])->toBe('on-sale');

    // The event sum is "on sale" as soon as one of its types is, and announces
    // the earliest start while none is.
    expect(ticketStatsResolve($summary)['rows'][0]['state'])->toBe('on-sale')
        ->and(ticketStatsResolve($summary, ['registrationTypeIds' => [$future->id, $later->id]])['rows'][0])
        ->toMatchArray(['state' => 'before-sale', 'salesStart' => now()->addDays(2)->toIso8601String()]);
});

it('keeps every number out of the props when the block is reduced to its status', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');
    ticketStatsSell($weekend, 7);
    ticketStatsQuota(8, 7, [$weekend]);

    foreach (['event', 'types'] as $mode) {
        $props = ticketStatsResolve($summary, [
            'mode' => $mode,
            'registrationTypeIds' => [$weekend->id],
            'display' => 'status',
            'fewLeftThreshold' => 3,
        ]);

        expect($props['display'])->toBe('status')
            ->and($props['rows'])->toHaveCount(1)
            ->and($props['rows'][0]['state'])->toBe('few-left')
            ->and($props['rows'][0]['sold'])->toBeNull()
            ->and($props['rows'][0]['total'])->toBeNull()
            ->and($props['rows'][0]['available'])->toBeNull();
    }
});

it('prefers the label and falls back to the event\'s name', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary(['name' => 'Wintercon']);
    ticketStatsType($summary, 'Weekend');

    expect(ticketStatsResolve($summary, ['label' => 'Tickets sold'])['heading'])->toBe('Tickets sold')
        ->and(ticketStatsResolve($summary, ['label' => ''])['heading'])->toBe('Wintercon')
        ->and(ticketStatsResolve($summary)['heading'])->toBe('Wintercon');
});

it('renders nothing for an unknown, foreign, draft, unlisted or archived event, or one with nothing to count', function (): void {
    $this->withBrand();
    $draft = ticketStatsSummary(['public_since' => null]);
    $unlisted = ticketStatsSummary(['visibility' => 'unlisted']);
    $archived = ticketStatsSummary(['archived_at' => Carbon::now()->subDay()]);
    $empty = ticketStatsSummary();
    $listed = ticketStatsSummary();

    foreach ([$draft, $unlisted, $archived] as $summary) {
        $weekend = ticketStatsType($summary, 'Weekend');
        ticketStatsSell($weekend, 3);
        ticketStatsQuota(10, 3, [$weekend]);
    }

    $weekend = ticketStatsType($listed, 'Weekend');

    $notFound = ['found' => false, 'heading' => null, 'display' => 'numbers', 'rows' => []];

    foreach (['draft' => $draft, 'unlisted' => $unlisted, 'archived' => $archived, 'no types' => $empty] as $case => $summary) {
        expect(ticketStatsResolve($summary))->toBe($notFound, $case);
    }

    expect((new TicketStatsBlock)->resolve(['eventId' => (string) Str::ulid()]))->toBe($notFound)
        // A `types` block whose types are not the event's resolves to nothing too.
        ->and(ticketStatsResolve($listed, ['mode' => 'types', 'registrationTypeIds' => [(string) Str::ulid()]]))->toBe($notFound)
        ->and(ticketStatsResolve($listed, ['mode' => 'types', 'registrationTypeIds' => [$weekend->id]])['found'])->toBeTrue();
});

it('never shows another brand the figures of this brand\'s event, cached or not', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');
    ticketStatsSell($weekend, 3);
    ticketStatsQuota(10, 3, [$weekend]);

    expect(ticketStatsResolve($summary)['found'])->toBeTrue();

    $otherBrand = Brand::factory()->withDomain('other-brand.test')->create();
    app(BrandContext::class)->set($otherBrand);

    expect(ticketStatsResolve($summary))->toBe(['found' => false, 'heading' => null, 'display' => 'numbers', 'rows' => []])
        // And the snapshot of its own empty event is its own.
        ->and(app(PublicTicketStats::class)->snapshot((string) $otherBrand->getKey(), $summary->event_id))->toBe(['types' => [], 'quotas' => []]);
});

it('serves the aggregates from the cache for a short while and counts a sale after it, and a renamed type at once', function (): void {
    $brand = $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');
    ticketStatsSell($weekend, 2);
    ticketStatsQuota(10, 2, [$weekend]);

    $resolve = fn (): array => ticketStatsResolve($summary, ['mode' => 'types', 'registrationTypeIds' => [$weekend->id]]);
    $reads = static fn (array $queries): int => count(array_filter($queries, static fn (string $query): bool => str_contains($query, '"registrations"')));

    $cold = queryBudgetQueries(function () use ($brand, $resolve): void {
        app(BrandContext::class)->set($brand);
        $resolve();
    });
    expect($reads($cold))->toBeGreaterThan(0);

    ticketStatsSell($weekend, 1);

    $warm = queryBudgetQueries(function () use ($brand, $resolve, &$served): void {
        app(BrandContext::class)->set($brand);
        $served = $resolve();
    });

    // A sale within the TTL is not in the numbers yet: nothing asked the registrations again.
    expect($reads($warm))->toBe(0)
        ->and($served['rows'][0]['sold'])->toBe(2);

    // A write to a type moves the event's scope, so a renamed type is right at once …
    $weekend->update(['name' => 'Weekend Plus']);
    app()->forgetScopedInstances();
    app(BrandContext::class)->set($brand);

    expect(collect($resolve()['rows'])->pluck('name')->all())->toBe(['Weekend Plus']);

    // … and the sale is counted once the TTL has passed.
    ticketStatsSell($weekend, 1);
    $this->travel(PublicTicketStats::SNAPSHOT_TTL_SECONDS + 1)->seconds();

    expect($resolve()['rows'][0]['sold'])->toBe(4);
});

it('reads the figures with two SQL aggregates over the registrations, never by loading the rows', function (): void {
    $brand = $this->withBrand();
    $summary = ticketStatsSummary();
    $early = ticketStatsType($summary, 'Early Bird');
    $regular = ticketStatsType($summary, 'Regular');
    ticketStatsSell($early, 15);
    ticketStatsSell($regular, 15, 'approved');
    ticketStatsQuota(100, 30, [$early, $regular]);

    $queries = queryBudgetQueries(function () use ($brand, $summary): void {
        app(BrandContext::class)->set($brand);

        expect(ticketStatsResolve($summary)['rows'][0]['sold'])->toBe(30);
    });
    $reads = array_values(array_filter($queries, static fn (string $query): bool => str_contains($query, '"registrations"')));

    // Sold per type, and what each quota's registrations account for: both sums.
    expect($reads)->toHaveCount(2)
        ->and(collect($reads)->every(static fn (string $query): bool => str_contains(strtolower($query), 'sum(')))->toBeTrue()
        ->and(count($queries))->toBeLessThanOrEqual(10);
});

it('limits the cached rendering to the next sale boundary of the selected types', function (): void {
    $this->freezeTime();
    $this->withBrand();
    $summary = ticketStatsSummary();
    $block = new TicketStatsBlock;
    $data = ['eventId' => $summary->event_id, 'mode' => 'event', 'registrationTypeIds' => [], 'display' => 'numbers', 'fewLeftThreshold' => 10, 'label' => null];

    expect($block->cacheTtlFor($data, 60))->toBe(60);

    $a = ticketStatsType($summary, 'A', ['sales_start' => now()->addSeconds(20)]);
    $b = ticketStatsType($summary, 'B', ['sales_start' => now()->subHour(), 'sales_end' => now()->addSeconds(40)]);

    expect($block->cacheTtlFor($data, 60))->toBe(20)
        // Only the selected types' boundaries count.
        ->and($block->cacheTtlFor([...$data, 'registrationTypeIds' => [$b->id]], 60))->toBe(40)
        ->and($block->cacheTtlFor([...$data, 'registrationTypeIds' => [$a->id]], 10))->toBe(10);
});

it('renders through the full static-page pipeline', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary(['name' => 'Xpertise Con']);
    $weekend = ticketStatsType($summary, 'Weekend');
    ticketStatsSell($weekend, 12);
    ticketStatsQuota(100, 12, [$weekend]);

    StaticPage::factory()->published()->create([
        'slug' => 'home',
        'blocks' => [
            ['type' => 'ticket-stats', 'data' => ['eventId' => $summary->event_id, 'mode' => 'event', 'registrationTypeIds' => [], 'display' => 'numbers', 'fewLeftThreshold' => 10, 'label' => null]],
        ],
    ]);

    $this->get('/pages/home')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('blocks.0.component', 'registration/blocks/TicketStatsBlock')
            ->where('blocks.0.props.found', true)
            ->where('blocks.0.props.heading', 'Xpertise Con')
            ->where('blocks.0.props.display', 'numbers')
            ->where('blocks.0.props.rows.0.name', null)
            ->where('blocks.0.props.rows.0.state', 'on-sale')
            ->where('blocks.0.props.rows.0.sold', 12)
            ->where('blocks.0.props.rows.0.total', 100)
            ->where('blocks.0.props.rows.0.available', 88));
});

it('flips a cached ticket-stats block from announced to on sale once the sale starts', function (): void {
    $brand = $this->withBrand();
    $summary = ticketStatsSummary();
    ticketStatsType($summary, 'Weekend', ['sales_start' => now()->addSeconds(20)]);
    $renderer = app(BlockCompositionRenderer::class);
    $blocks = [['type' => 'ticket-stats', 'data' => ['eventId' => $summary->event_id]]];
    $state = fn (): string => $renderer->renderCached($brand->getKey(), $blocks)[0]['props']['rows'][0]['state'];

    expect($state())->toBe('before-sale');

    $this->travel(25)->seconds();

    expect($state())->toBe('on-sale');
});

/**
 * The same flip through the guest page cache (D-PLT-15): the page holding the
 * block is kept fresh no longer than the block, so a guest sees "on sale" at
 * the sale start rather than up to a page TTL (and its grace) later.
 */
it('flips the block for guests served from the page cache once the sale starts', function (): void {
    // Frozen, so a second boundary between a write and its check cannot shift a TTL.
    $this->freezeTime();
    config([
        'cache.stores.ticket-stats-page-cache' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'ticket-stats-page-cache',
        'platform.page_cache.enabled' => true,
    ]);
    app()->forgetScopedInstances();
    $this->withBrand();
    $summary = ticketStatsSummary();
    ticketStatsType($summary, 'Weekend', ['sales_start' => now()->addSeconds(20)]);
    StaticPage::factory()->published()->create([
        'slug' => 'stats',
        'blocks' => [['type' => 'ticket-stats', 'data' => ['eventId' => $summary->event_id]]],
    ]);

    $this->get('/pages/stats')
        ->assertHeader('X-Page-Cache', 'miss')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('blocks.0.props.rows.0.state', 'before-sale'));

    $this->travel(10)->seconds();
    app()->forgetScopedInstances();
    $this->get('/pages/stats')->assertHeader('X-Page-Cache', 'hit');

    $this->travel(15)->seconds();
    app()->forgetScopedInstances();
    $this->get('/pages/stats')
        ->assertHeader('X-Page-Cache', 'miss')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('blocks.0.props.rows.0.state', 'on-sale'));
});

it('shares one rendering between two viewers without leaking either one', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');
    ticketStatsSell($weekend, 2);
    ticketStatsQuota(10, 2, [$weekend]);
    StaticPage::factory()->published()->create([
        'slug' => 'stats',
        'blocks' => [['type' => 'ticket-stats', 'data' => ['eventId' => $summary->event_id]]],
    ]);
    $ada = User::factory()->create();

    $guest = $this->get('/pages/stats')->assertOk()->viewData('page')['props']['blocks'];
    app()->forgetScopedInstances();
    auth()->forgetGuards();
    $signedIn = $this->actingAs($ada)->get('/pages/stats')->assertOk()->viewData('page')['props']['blocks'];

    expect($signedIn)->toBe($guest)
        ->and(json_encode($signedIn))->not->toContain($ada->email);
});

it('offers the editor the registration types of the brand\'s events that are not archived, with their visibility', function (): void {
    $brand = $this->withBrand();
    $summary = ticketStatsSummary();
    $archived = ticketStatsSummary(['archived_at' => Carbon::now()->subDay()]);
    $draft = ticketStatsSummary(['public_since' => null]);
    $weekend = ticketStatsType($summary, 'Weekend');
    $crew = ticketStatsType($summary, 'Crew', ['visibility' => RegistrationVisibility::InviteOnly]);
    ticketStatsType($archived, 'Last year');
    // A draft event is the operator's to work on: its types are offered.
    $preview = ticketStatsType($draft, 'Preview');

    $otherBrand = Brand::factory()->withDomain('other-brand.test')->create();
    app(BrandContext::class)->set($otherBrand);
    $foreign = ticketStatsSummary(['name' => 'Elsewhere']);
    ticketStatsType($foreign, 'Foreign');
    app(BrandContext::class)->set($brand);

    $block = new TicketStatsBlock;
    $options = app(BlockEditorContexts::class)->optionsFor($brand, BlockEditorSurface::Page, [$block]);

    expect($options)->toHaveKey('ticket-stats')
        ->and($options['ticket-stats']['types'])->toHaveCount(3)
        ->and(collect($options['ticket-stats']['types'])->pluck('name')->sort()->values()->all())->toBe(['Crew', 'Preview', 'Weekend'])
        ->and(collect($options['ticket-stats']['types'])->firstWhere('id', $crew->id))->toBe([
            'id' => $crew->id,
            'eventId' => $summary->event_id,
            'name' => 'Crew',
            'visibility' => 'invite_only',
        ])
        ->and(collect($options['ticket-stats']['types'])->firstWhere('id', $weekend->id)['visibility'])->toBe('public')
        ->and(collect($options['ticket-stats']['types'])->firstWhere('id', $preview->id)['eventId'])->toBe($draft->event_id);

    // Nothing to offer is no entry, and an operator-wide footer column has no brand.
    $empty = Brand::factory()->withDomain('empty-brand.test')->create();

    expect(app(BlockEditorContexts::class)->optionsFor($empty, BlockEditorSurface::Page, [$block]))->toBe([])
        ->and(app(BlockEditorContexts::class)->optionsFor(null, BlockEditorSurface::FooterColumn, [$block]))->toBe([]);
});

it('does not offer the editor a type that grants neither an admission nor a seat, and offers one that grants either (D-REG-34)', function (): void {
    $brand = $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');
    $seat = ticketStatsType($summary, 'Seat only', ['grants' => ticketStatsGrants('seat')]);
    $exhibitor = ticketStatsType($summary, 'Exhibitor', ['grants' => ticketStatsGrants('admission and claim')]);
    // The prod case (SX31): an invite-only "test" type with no grants at all, and a booth that only claims a resource.
    ticketStatsType($summary, 'Test', ['grants' => ticketStatsGrants('none'), 'visibility' => RegistrationVisibility::InviteOnly]);
    ticketStatsType($summary, 'Booth', ['grants' => ticketStatsGrants('claim')]);

    $options = app(BlockEditorContexts::class)->optionsFor($brand, BlockEditorSurface::Page, [new TicketStatsBlock]);

    expect(collect($options['ticket-stats']['types'])->pluck('id')->sort()->values()->all())
        ->toBe(collect([$weekend->id, $seat->id, $exhibitor->id])->sort()->values()->all());
});

it('offers the editor nothing when every type of the brand\'s events takes no place', function (): void {
    $brand = $this->withBrand();
    $summary = ticketStatsSummary();
    ticketStatsType($summary, 'Test', ['grants' => ticketStatsGrants('none')]);
    ticketStatsType($summary, 'Booth', ['grants' => ticketStatsGrants('claim')]);

    expect(app(BlockEditorContexts::class)->optionsFor($brand, BlockEditorSurface::Page, [new TicketStatsBlock]))->toBe([]);
});

it('validates the stored payload: a list of type ULIDs, a mode, a display and a threshold', function (): void {
    $this->withBrand();
    $validator = new class
    {
        use ValidatesBlockComposition;

        /**
         * @param  array<int, array<string, mixed>>  $blocks
         * @return array<int, array<string, mixed>>
         */
        public function run(array $blocks): array
        {
            return $this->validateBlocks(app(BlockRegistry::class), $blocks, null);
        }
    };
    $valid = ['eventId' => (string) Str::ulid(), 'mode' => 'types', 'registrationTypeIds' => [(string) Str::ulid()], 'display' => 'status', 'fewLeftThreshold' => 5, 'label' => null];

    expect($validator->run([['type' => 'ticket-stats', 'data' => $valid]]))->toHaveCount(1);

    $refuses = static function (array $changes, string $field) use ($validator, $valid): void {
        expect(fn () => $validator->run([['type' => 'ticket-stats', 'data' => [...$valid, ...$changes]]]))
            ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('blocks.0.data.'.$field));
    };

    $refuses(['eventId' => ''], 'eventId');
    $refuses(['mode' => 'all'], 'mode');
    $refuses(['display' => 'bar'], 'display');
    $refuses(['fewLeftThreshold' => -1], 'fewLeftThreshold');
    // The per-type list needs at least one type; the event sum does not.
    $refuses(['registrationTypeIds' => []], 'registrationTypeIds');
    $refuses(['registrationTypeIds' => ['not-a-ulid']], 'registrationTypeIds.0');

    expect($validator->run([['type' => 'ticket-stats', 'data' => [...$valid, 'mode' => 'event', 'registrationTypeIds' => []]]]))->toHaveCount(1);
});

it('adds up sold and available to the total when a type that takes no place draws on the same quota (#811)', function (): void {
    $this->withBrand();
    $summary = ticketStatsSummary();
    $weekend = ticketStatsType($summary, 'Weekend');
    // Grants neither an admission nor a seat, so the figures leave it out of
    // "sold", yet it shares the quota and its sale consumes a unit there.
    $booth = ticketStatsType($summary, 'Booth', ['grants' => ticketStatsGrants('claim')]);
    ticketStatsSell($weekend, 9);
    ticketStatsSell($booth, 1);
    ticketStatsQuota(20, 10, [$weekend, $booth]);

    $row = ticketStatsFigures(ticketStatsResolve($summary))['event'];

    expect($row['sold'] + $row['available'])->toBe($row['total'])
        ->and($row)->toMatchArray(['sold' => 9, 'available' => 10]);
});
