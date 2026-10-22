<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\RowAwaiting;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceClaim;

/**
 * What the dashboard and the metrics say of row tickets (#614, D-RES-13, R8):
 * the "needs attention" line `resources.unplaced.{event}` also counts the tickets
 * of a row ticket without a seat and the bank transfers past their due day, and
 * three gauges carry the same numbers. The clock stands at 2026-10-17 12:00 UTC.
 *
 * Helper names prefixed `rowAttention*` (Pest helpers are process-global).
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
    $this->brand = $this->withBrand();
    $this->activateModule('resources');
});

/** An event of the brand with a plan, a category and a row of four. */
function rowAttentionEvent(Brand $brand, string $name, string $startsAt, string $endsAt): array
{
    $eventId = seatingProjectWindow((string) Str::ulid(), (string) $brand->getKey(), $startsAt, $endsAt, 'UTC', $name)->event_id;
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId, ['published_at' => now()]);

    return ['eventId' => $eventId, 'type' => $type, 'plan' => $plan];
}

/** A row claim holding a row of four, with `$tickets` tickets nobody has picked a seat for. */
function rowAttentionClaim(array $event, string $label, int $tickets = 0, ?RowAwaiting $awaiting = null, ?string $dueOn = null, string $createdAt = '2026-10-15 09:00:00'): ResourceClaim
{
    ['row' => $row, 'places' => $places] = seatingRowOfPlaces($event['plan'], $event['type'], 4, $label);
    $claim = ResourceClaim::factory()
        ->forEvent($event['eventId'])
        ->forRow($row->id, 2, 4)
        ->placed()
        ->create([
            'quantity' => 4,
            'awaiting' => $awaiting,
            'awaiting_since' => $awaiting === null ? null : $createdAt,
            'settlement_due_on' => $dueOn,
        ]);

    // A row claim holds every place of its row, unbound until somebody picks.
    foreach ($places as $place) {
        seatingBooking($place, seatingWindow($event['eventId']), $claim->registration_id, $claim);
    }

    for ($i = 0; $i < $tickets; $i++) {
        $ticket = seatingAdmission($claim->registration_id, $event['eventId'], (string) Str::ulid(), (string) Str::ulid());
        ResourceAdmission::withoutBrandScope()->whereKey($ticket->id)->update(['created_at' => $createdAt]);
    }

    return $claim;
}

it('counts the tickets without a seat and the overdue transfers into the event\'s line, beside the claims', function (): void {
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.attn-row.test');
    $event = rowAttentionEvent($this->brand, 'Kon A 2026', '2026-10-20 08:00:00', '2026-10-22 16:00:00');

    // Two claims without a place (the existing count) ...
    seatingClaim($event['eventId'], (string) Str::ulid(), (string) Str::ulid(), [$event['type']->id], 1, ClaimState::Unplaced);
    seatingClaim($event['eventId'], (string) Str::ulid(), (string) Str::ulid(), [$event['type']->id], 1, ClaimState::Unplaced);
    // ... three tickets of a row ticket without a seat ...
    rowAttentionClaim($event, 'Reihe 1', 3, createdAt: '2026-10-14 10:00:00');
    // ... one transfer a day overdue, one due today (not overdue), an application, a door payment.
    rowAttentionClaim($event, 'Reihe 2', awaiting: RowAwaiting::BankTransfer, dueOn: '2026-10-16');
    rowAttentionClaim($event, 'Reihe 3', awaiting: RowAwaiting::BankTransfer, dueOn: '2026-10-17');
    rowAttentionClaim($event, 'Reihe 4', awaiting: RowAwaiting::Approval);
    rowAttentionClaim($event, 'Reihe 5', awaiting: RowAwaiting::OnSite);

    $items = dashboardAttentionFor($reader, 'admin.attn-row.test');

    expect($items)->toHaveCount(1)
        ->and($items[0]['key'])->toBe("resources.unplaced.{$event['eventId']}")
        ->and($items[0]['label'])->toBe('Seat claims without a place: Kon A 2026')
        // 2 claims + 3 tickets + 1 overdue transfer.
        ->and($items[0]['count'])->toBe(6)
        // The oldest case is the tickets of 14 October, older than the overdue transfer's due day of the 16th.
        ->and($items[0]['oldestAt'])->toBe('2026-10-14T10:00:00+00:00')
        ->and($items[0]['url'])->toBe("/admin/events/{$event['eventId']}/seating/unplaced")
        // The event starts within seven days.
        ->and($items[0]['severity'])->toBe('warning');
});

it('gives an event whose only open case is a ticket without a seat, or an overdue transfer, its own line', function (): void {
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.attn-row.test');
    $tickets = rowAttentionEvent($this->brand, 'Kon Tickets', '2026-11-20 08:00:00', '2026-11-22 16:00:00');
    $transfers = rowAttentionEvent($this->brand, 'Kon Transfers', '2026-10-19 08:00:00', '2026-10-21 16:00:00');
    $quiet = rowAttentionEvent($this->brand, 'Kon Quiet', '2026-10-25 08:00:00', '2026-10-26 16:00:00');
    rowAttentionClaim($tickets, 'Reihe 1', 2);
    rowAttentionClaim($transfers, 'Reihe 1', awaiting: RowAwaiting::BankTransfer, dueOn: '2026-10-01');
    // An application and a transfer that is not overdue yet are the pending tab's, not the line's.
    rowAttentionClaim($quiet, 'Reihe 1', awaiting: RowAwaiting::Approval);
    rowAttentionClaim($quiet, 'Reihe 2', awaiting: RowAwaiting::BankTransfer, dueOn: '2026-10-30');

    $items = collect(dashboardAttentionFor($reader, 'admin.attn-row.test'))->keyBy('key');

    expect($items->keys()->sort()->values()->all())->toBe(collect(["resources.unplaced.{$tickets['eventId']}", "resources.unplaced.{$transfers['eventId']}"])->sort()->values()->all())
        ->and($items["resources.unplaced.{$tickets['eventId']}"]['count'])->toBe(2)
        ->and($items["resources.unplaced.{$tickets['eventId']}"]['severity'])->toBe('info')
        ->and($items["resources.unplaced.{$transfers['eventId']}"]['count'])->toBe(1)
        ->and($items["resources.unplaced.{$transfers['eventId']}"]['oldestAt'])->toBe('2026-10-01T00:00:00+00:00')
        ->and($items["resources.unplaced.{$transfers['eventId']}"]['severity'])->toBe('warning');
});

it('counts nothing of an event that has ended, a released claim or a revoked ticket', function (): void {
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.attn-row.test');
    $ended = rowAttentionEvent($this->brand, 'Kon 2025', '2026-10-10 08:00:00', '2026-10-12 16:00:00');
    $open = rowAttentionEvent($this->brand, 'Kon 2026', '2026-10-20 08:00:00', '2026-10-22 16:00:00');
    rowAttentionClaim($ended, 'Reihe 1', 2);
    rowAttentionClaim($ended, 'Reihe 2', awaiting: RowAwaiting::BankTransfer, dueOn: '2026-10-01');
    $released = rowAttentionClaim($open, 'Reihe 1', 2, awaiting: RowAwaiting::BankTransfer, dueOn: '2026-10-01');
    $released->forceFill(['state' => ClaimState::Released])->save();
    $revoked = rowAttentionClaim($open, 'Reihe 2');
    seatingAdmission($revoked->registration_id, $open['eventId'], (string) Str::ulid(), (string) Str::ulid(), ResourceAdmission::STATE_REVOKED);

    expect(dashboardAttentionFor($reader, 'admin.attn-row.test'))->toBe([]);
});

it('offers the line only to a console user who may look at seating', function (): void {
    [, $user] = dashboardConsoleOperator([], 'admin.attn-row.test');
    $event = rowAttentionEvent($this->brand, 'Kon A 2026', '2026-10-20 08:00:00', '2026-10-22 16:00:00');
    rowAttentionClaim($event, 'Reihe 1', 2);

    expect(dashboardAttentionFor($user, 'admin.attn-row.test'))->toBe([]);
});

it('carries the same numbers as gauges: unpicked tickets, open row tickets by reason, overdue transfers', function (): void {
    $event = rowAttentionEvent($this->brand, 'Kon A 2026', '2026-10-20 08:00:00', '2026-10-22 16:00:00');
    $ended = rowAttentionEvent($this->brand, 'Kon 2025', '2026-10-10 08:00:00', '2026-10-12 16:00:00');
    rowAttentionClaim($event, 'Reihe 1', 3);
    rowAttentionClaim($event, 'Reihe 2', awaiting: RowAwaiting::BankTransfer, dueOn: '2026-10-16');
    rowAttentionClaim($event, 'Reihe 3', awaiting: RowAwaiting::BankTransfer, dueOn: '2026-10-18');
    rowAttentionClaim($event, 'Reihe 4', awaiting: RowAwaiting::Approval);
    rowAttentionClaim($event, 'Reihe 5', awaiting: RowAwaiting::OnSite);
    rowAttentionClaim($event, 'Reihe 6', awaiting: RowAwaiting::Invoice);
    // An ended event counts nowhere.
    rowAttentionClaim($ended, 'Reihe 1', 4, awaiting: RowAwaiting::BankTransfer, dueOn: '2026-10-01');

    $metrics = seatingMetricsScrape();
    $slug = $this->brand->slug;

    expect($metrics)->toContain('konventix_resource_row_holders_unpicked{brand="'.$slug.'"} 3')
        ->and($metrics)->toContain('konventix_resource_row_tickets_pending{brand="'.$slug.'",reason="bank_transfer"} 2')
        ->and($metrics)->toContain('konventix_resource_row_tickets_pending{brand="'.$slug.'",reason="approval"} 1')
        ->and($metrics)->toContain('konventix_resource_row_tickets_pending{brand="'.$slug.'",reason="on_site"} 1')
        ->and($metrics)->toContain('konventix_resource_row_tickets_pending{brand="'.$slug.'",reason="invoice"} 1')
        ->and($metrics)->toContain('konventix_resource_row_tickets_overdue{brand="'.$slug.'"} 1');
});
