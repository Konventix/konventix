<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\RowAwaiting;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceRowReminder;
use Konventix\Resources\Queries\PendingRowTicketsOverviewQuery;
use Konventix\Resources\Queries\PendingRowTicketsQuery;
use Konventix\Resources\Queries\UnpickedRowHoldersOverviewQuery;
use Konventix\Resources\Queries\UnpickedRowHoldersQuery;

/**
 * The organiser's two row-ticket lists on the seat assignment page (#614,
 * D-RES-13, D-RES-10, design §8) and what they feed: the tickets of a row
 * ticket without a seat (who, which row, which group, the last reminder) and
 * the rows held for an approval or a payment (which reason, the transfer's due
 * day and whether it passed, links to the existing hand-cancellation lists).
 * Rows are created before the admin-host request (.ai/rules/seating.md). The
 * clock stands at 2027-05-10 12:00 UTC.
 *
 * Helper names prefixed `rowLists*` (Pest helpers are process-global).
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-05-10 12:00:00', 'UTC'));
    $this->brand = $this->withBrand();
    $this->activateModule('resources');
    $this->eventId = seatingEventWindow($this->brand, 'SXLan 2027');
    $this->type = seatingCategory($this->eventId);
    $this->plan = seatingPlan($this->eventId, ['published_at' => now()]);
});

function rowListsUrl(string $eventId): string
{
    return "http://admin.seating.test/admin/events/{$eventId}/seating/unplaced";
}

/** A row of `$seats` places and a claim that holds it. */
function rowListsClaim(object $test, string $label, ?string $registrantId = null, ?string $groupName = null, ?string $eventId = null): array
{
    $eventId ??= $test->eventId;
    ['row' => $row, 'places' => $places] = seatingRowOfPlaces($test->plan, $test->type, 4, $label);
    $claim = ResourceClaim::factory()
        ->forEvent($eventId)
        ->forRegistrant($registrantId ?? (string) Str::ulid())
        ->forRow($row->id, 2, 4, $groupName)
        ->placed()
        ->create(['quantity' => 4, 'confirmed_at' => now()]);

    return ['claim' => $claim, 'row' => $row, 'places' => $places];
}

/** A claim waiting for something, with its row label. */
function rowListsPending(object $test, string $label, RowAwaiting $awaiting, string $since, ?string $dueOn = null, ?string $registrantId = null): ResourceClaim
{
    $made = rowListsClaim($test, $label, $registrantId);
    $made['claim']->forceFill([
        'awaiting' => $awaiting,
        'awaiting_since' => $since,
        'settlement_due_on' => $dueOn,
        'confirmed_at' => null,
    ])->save();

    return $made['claim'];
}

function rowListsTicket(ResourceClaim $claim, ?string $holderId, ?string $buyerId): ResourceAdmission
{
    return seatingAdmission($claim->registration_id, $claim->event_id, $holderId, $buyerId);
}

function rowListsMember(Brand $brand, string $name): User
{
    $user = User::factory()->create(['name' => $name, 'username' => Str::slug($name)]);
    BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $user->getKey()]);

    return $user;
}

it('lists the tickets of a row ticket that nobody has picked a seat for, with who is asked and when they last were', function (): void {
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources']);
    $buyer = rowListsMember($this->brand, 'Käthe Käuferin');
    $holder = rowListsMember($this->brand, 'Hans Halter');
    $seated = rowListsMember($this->brand, 'Berta Sitzt');

    $clan = rowListsClaim($this, 'Reihe 3', $buyer->id, 'Die Kellerkinder');
    $open = rowListsTicket($clan['claim'], $holder->id, $buyer->id);
    $unhanded = rowListsTicket($clan['claim'], null, $buyer->id);
    $picked = rowListsTicket($clan['claim'], $seated->id, $buyer->id);
    seatingBooking($clan['places'][0], seatingWindow($this->eventId), $clan['claim']->registration_id, $clan['claim'])->forceFill(['admission_id' => $picked->id])->save();
    // A released booking is no seat; a revoked ticket is no ticket.
    $gaveUp = rowListsTicket($clan['claim'], $seated->id, $buyer->id);
    seatingBooking($clan['places'][1], seatingWindow($this->eventId), $clan['claim']->registration_id, $clan['claim'], BookingState::Released)->forceFill(['admission_id' => $gaveUp->id])->save();
    seatingAdmission($clan['claim']->registration_id, $this->eventId, $holder->id, $buyer->id, ResourceAdmission::STATE_REVOKED);

    // Receipts: the holder got the first stage, the buyer (asked for the unhanded ticket) both.
    foreach ([[$holder->id, '7d', '2027-05-03 07:00:00'], [$buyer->id, '7d', '2027-05-03 07:00:00'], [$buyer->id, '1d', '2027-05-09 07:00:00']] as [$userId, $stage, $sentAt]) {
        $receipt = new ResourceRowReminder(['claim_id' => $clan['claim']->id, 'user_id' => $userId, 'stage' => $stage, 'sent_at' => $sentAt]);
        $receipt->forceFill(['brand_id' => $this->brand->id])->save();
    }

    // Not listed: a single ticket's claim, a row claim without a row, another event's.
    $single = seatingClaim($this->eventId, (string) Str::ulid(), $buyer->id, [$this->type->id], 2, ClaimState::Placed);
    rowListsTicket($single, $holder->id, $buyer->id);
    $noRow = rowListsClaim($this, 'Reihe 9')['claim'];
    $noRow->forceFill(['state' => ClaimState::Unplaced])->save();
    rowListsTicket($noRow, $holder->id, $buyer->id);
    $elsewhere = seatingEventWindow($this->brand);
    rowListsTicket(rowListsClaim($this, 'Reihe 7', eventId: $elsewhere)['claim'], $holder->id, $buyer->id);

    $this->actingAs($admin)->get(rowListsUrl($this->eventId))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/seating/Unplaced')
            ->has('unpickedRowHolders', 3)
            ->where('unpickedRowHolders.0.admissionId', $open->id)
            ->where('unpickedRowHolders.0.claimId', $clan['claim']->id)
            ->where('unpickedRowHolders.0.rowId', $clan['row']->id)
            ->where('unpickedRowHolders.0.rowLabel', 'Reihe 3')
            ->where('unpickedRowHolders.0.groupName', 'Die Kellerkinder')
            ->where('unpickedRowHolders.0.holderName', 'Hans Halter')
            ->where('unpickedRowHolders.0.buyerName', 'Käthe Käuferin')
            // #788
            ->where('unpickedRowHolders.0.holderUsername', 'hans-halter')
            ->where('unpickedRowHolders.0.buyerUsername', 'kathe-kauferin')
            ->where('unpickedRowHolders.0.registrationUrl', null)
            ->where('unpickedRowHolders.0.lastReminderAt', '2027-05-03T07:00:00+00:00')
            // Not handed out: the buyer is the one who was asked, and last on 9 May.
            ->where('unpickedRowHolders.1.admissionId', $unhanded->id)
            ->where('unpickedRowHolders.1.holderName', null)
            ->where('unpickedRowHolders.1.lastReminderAt', '2027-05-09T07:00:00+00:00')
            // The ticket whose seat was given up is listed again; nobody was written to.
            ->where('unpickedRowHolders.2.admissionId', $gaveUp->id)
            ->where('unpickedRowHolders.2.lastReminderAt', null)
            ->has('pendingRowTickets', 0));
});

it('links the buyer\'s registration only for a viewer who may open registrations', function (): void {
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'registration.view-registrations']);
    $buyer = rowListsMember($this->brand, 'Käthe Käuferin');
    $clan = rowListsClaim($this, 'Reihe 3', $buyer->id);
    rowListsTicket($clan['claim'], null, $buyer->id);
    rowListsPending($this, 'Reihe 4', RowAwaiting::Approval, '2027-05-09 08:00:00', registrantId: $buyer->id);

    $registrationId = $clan['claim']->registration_id;

    $this->actingAs($admin)->get(rowListsUrl($this->eventId))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('unpickedRowHolders.0.registrationUrl', route('admin.registrations.show', $registrationId, absolute: false))
            ->where('pendingRowTickets.0.registrationUrl', fn (string $url): bool => str_starts_with($url, '/admin/registrations/')));
});

it('lists the rows held for an approval or a payment, overdue transfers first, with the existing cancellation lists', function (): void {
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'commerce.view-orders', 'commerce.book-manual-payment']);
    $buyer = rowListsMember($this->brand, 'Käthe Käuferin');

    $application = rowListsPending($this, 'Reihe 1', RowAwaiting::Approval, '2027-05-01 08:00:00', registrantId: $buyer->id);
    $overdue = rowListsPending($this, 'Reihe 2', RowAwaiting::BankTransfer, '2027-05-05 08:00:00', '2027-05-09');
    $dueToday = rowListsPending($this, 'Reihe 3', RowAwaiting::BankTransfer, '2027-05-03 08:00:00', '2027-05-10');
    $door = rowListsPending($this, 'Reihe 4', RowAwaiting::OnSite, '2027-05-02 08:00:00');
    $invoice = rowListsPending($this, 'Reihe 5', RowAwaiting::Invoice, '2027-05-04 08:00:00');
    $application->forceFill(['group_name' => 'Die Kellerkinder'])->save();

    // Not listed: nothing awaited, a released claim, another event's.
    rowListsClaim($this, 'Reihe 6');
    rowListsPending($this, 'Reihe 7', RowAwaiting::BankTransfer, '2027-05-01 08:00:00', '2027-05-02')->forceFill(['state' => ClaimState::Released])->save();
    $elsewhere = seatingEventWindow($this->brand);
    $other = rowListsClaim($this, 'Reihe 8', eventId: $elsewhere)['claim'];
    $other->forceFill(['awaiting' => RowAwaiting::Approval, 'awaiting_since' => '2027-05-01 08:00:00'])->save();

    $this->actingAs($admin)->get(rowListsUrl($this->eventId))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('pendingRowTickets', 5)
            // The overdue transfer on top (a computed state, the brand's own today
            // is 10 May); the rest oldest first.
            ->where('pendingRowTickets.0.claimId', $overdue->id)
            ->where('pendingRowTickets.0.awaiting', 'bank_transfer')
            ->where('pendingRowTickets.0.dueOn', '2027-05-09')
            ->where('pendingRowTickets.0.overdue', true)
            ->where('pendingRowTickets.0.rowLabel', 'Reihe 2')
            ->where('pendingRowTickets.0.seats', 4)
            ->where('pendingRowTickets.0.listUrl', route('admin.orders.index', ['view' => 'awaiting-settlement', 'provider' => 'bank_transfer', 'event' => $this->eventId], absolute: false))
            ->where('pendingRowTickets.1.claimId', $application->id)
            ->where('pendingRowTickets.1.awaiting', 'approval')
            ->where('pendingRowTickets.1.buyerName', 'Käthe Käuferin')
            ->where('pendingRowTickets.1.groupName', 'Die Kellerkinder')
            ->where('pendingRowTickets.1.since', '2027-05-01T08:00:00+00:00')
            ->where('pendingRowTickets.1.dueOn', null)
            ->where('pendingRowTickets.1.overdue', false)
            ->where('pendingRowTickets.1.listUrl', null)
            ->where('pendingRowTickets.2.claimId', $door->id)
            ->where('pendingRowTickets.2.awaiting', 'on_site')
            ->where('pendingRowTickets.2.listUrl', route('admin.events.pos.index', $this->eventId, absolute: false))
            ->where('pendingRowTickets.3.claimId', $dueToday->id)
            ->where('pendingRowTickets.3.dueOn', '2027-05-10')
            ->where('pendingRowTickets.3.overdue', false)
            ->where('pendingRowTickets.4.claimId', $invoice->id)
            ->where('pendingRowTickets.4.awaiting', 'invoice')
            ->where('pendingRowTickets.4.listUrl', null));
});

it('offers a link to a cancellation list only to a viewer who may open it', function (): void {
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources']);
    rowListsPending($this, 'Reihe 2', RowAwaiting::BankTransfer, '2027-05-05 08:00:00', '2027-05-09');
    rowListsPending($this, 'Reihe 4', RowAwaiting::OnSite, '2027-05-02 08:00:00');

    $this->actingAs($admin)->get(rowListsUrl($this->eventId))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('pendingRowTickets', 2)
            ->where('pendingRowTickets.0.listUrl', null)
            ->where('pendingRowTickets.1.listUrl', null)
            ->where('pendingRowTickets.0.registrationUrl', null));
});

it('leaves a row ticket off the list once it is paid, decided or cancelled', function (): void {
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources']);
    $claim = rowListsPending($this, 'Reihe 2', RowAwaiting::BankTransfer, '2027-05-05 08:00:00', '2027-05-09');

    $this->actingAs($admin)->get(rowListsUrl($this->eventId))->assertInertia(fn (AssertableInertia $page) => $page->has('pendingRowTickets', 1));

    // The money was booked: Registration confirms, the projection clears.
    seatingConfirm($this->eventId, $this->brand->id, [seatingRowGrantPayload([$this->type->id], 2, 4)], $claim->registration_id);

    $this->actingAs($admin)->get(rowListsUrl($this->eventId))->assertInertia(fn (AssertableInertia $page) => $page->has('pendingRowTickets', 0));

    // A request leaves no brand in context; rows are created before the next.
    $this->withBrand($this->brand);
    $other = rowListsPending($this, 'Reihe 3', RowAwaiting::OnSite, '2027-05-05 08:00:00');
    seatingCancelRegistration($other->registration_id);

    $this->actingAs($admin)->get(rowListsUrl($this->eventId))->assertInertia(fn (AssertableInertia $page) => $page->has('pendingRowTickets', 0));
});

it('answers the page without view-resources with 403', function (): void {
    [, $nobody] = seatingOperator(['platform.access-admin']);

    $this->actingAs($nobody)->get(rowListsUrl($this->eventId))->assertForbidden();
});

it('reads only what the console scope allows: the Queries narrow a hand-crafted brand list', function (): void {
    [$operator, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources']);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $this->brand->forceFill(['operator_id' => $operator->getKey()])->save();
    $this->withBrand($other);
    $this->activateModule('resources', $other);
    $foreignEvent = seatingEventWindow($other, 'Other 2027');
    $foreignType = seatingCategory($foreignEvent);
    $foreignPlan = seatingPlan($foreignEvent, ['published_at' => now()]);
    ['row' => $foreignRow] = seatingRowOfPlaces($foreignPlan, $foreignType, 4, 'Reihe 1');
    $foreign = ResourceClaim::factory()->forEvent($foreignEvent)->forRow($foreignRow->id, 2, 4)->placed()->create(['quantity' => 4, 'awaiting' => RowAwaiting::Approval, 'awaiting_since' => now()]);
    rowListsTicket($foreign, (string) Str::ulid(), (string) Str::ulid());

    $this->withBrand($this->brand);
    $mine = rowListsPending($this, 'Reihe 2', RowAwaiting::Approval, '2027-05-05 08:00:00');
    rowListsTicket($mine, (string) Str::ulid(), (string) Str::ulid());

    // A system actor reads what it asks for, brand by brand ...
    $system = app(ActionDispatcher::class)->as(Actor::system('resources:test'));

    expect($system->query(PendingRowTicketsQuery::class, [$this->brand->id], $this->eventId)->pluck('id')->all())->toBe([$mine->id])
        ->and($system->query(PendingRowTicketsQuery::class, [$this->brand->id], $foreignEvent)->count())->toBe(0)
        ->and($system->query(UnpickedRowHoldersQuery::class, [$this->brand->id], $foreignEvent)->count())->toBe(0)
        ->and($system->query(UnpickedRowHoldersQuery::class, [$other->id], $foreignEvent)->count())->toBe(1);

    // ... a brand user reads only the brand they work in ...
    $user = brandConsoleUser($this->brand, ['platform.access-admin', 'resources.view-resources']);
    resourcesConsoleSignIn($operator, $user, $this->brand->getKey());
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(PendingRowTicketsQuery::class, [$this->brand->id, $other->id], $this->eventId)->pluck('id')->all())->toBe([$mine->id])
        ->and($dispatcher->query(PendingRowTicketsQuery::class, [$this->brand->id, $other->id], $foreignEvent)->count())->toBe(0)
        ->and($dispatcher->query(UnpickedRowHoldersQuery::class, [$this->brand->id, $other->id], $foreignEvent)->count())->toBe(0)
        ->and(collect($dispatcher->query(UnpickedRowHoldersOverviewQuery::class, [$this->brand->id, $other->id])->toBase()->get())->pluck('brand_id')->unique()->all())->toBe([$this->brand->id])
        ->and($dispatcher->query(PendingRowTicketsOverviewQuery::class, [$this->brand->id, $other->id])->toBase()->get()->all())->toBe([]);

    // ... and an operator user whose console scope is not resolved reads nothing.
    app()->forgetScopedInstances();
    resourcesConsoleSignIn($operator, $admin, resolveScope: false);

    expect($dispatcher->query(PendingRowTicketsQuery::class, [$this->brand->id, $other->id], $this->eventId)->count())->toBe(0)
        ->and($dispatcher->query(UnpickedRowHoldersQuery::class, [$this->brand->id, $other->id], $this->eventId)->count())->toBe(0);
});
