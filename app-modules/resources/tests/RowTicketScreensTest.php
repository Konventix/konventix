<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Seating\SeatUnitAdjustment;
use Konventix\Platform\Seating\SeatUnitLedger;
use Konventix\Resources\Actions\AssignPlaceToAdmission;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Support\BuildSeatSummary;

/**
 * The screens of a row ticket (#613, ADR-0090 design §7.4): the organiser's
 * Row tickets tab on the seat assignment page with its move targets, the
 * move and the swap; the buyer's row card on "Meine Registrierung", the
 * "Change row" page behind the picker's own route and its post; and the
 * per-ticket picker, which opens on the row and lets only the holder pick.
 * Admin-host rows are created before the request (.ai/rules/seating.md).
 *
 * Helpers prefixed `rowScreens*` (Pest helpers are process-global).
 */
function rowScreensAdminUrl(string $path): string
{
    return 'http://admin.seating.test/admin'.$path;
}

function rowScreensLedger(): void
{
    app()->instance(SeatUnitLedger::class, new class implements SeatUnitLedger
    {
        public function adjust(string $brandId, string $registrationId, int $seatUnits, string $changeId): SeatUnitAdjustment
        {
            return SeatUnitAdjustment::applied(4, $seatUnits);
        }
    });
}

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('resources');
});

it('lists the event\'s row tickets on their own tab: row, buyer, people and seats, picks and every ticket', function (): void {
    $buyer = User::factory()->create(['name' => 'Berta Beispiel']);
    $holder = User::factory()->create(['name' => 'Hans Halter']);
    foreach ([$buyer, $holder] as $member) {
        BrandMembership::factory()->create(['brand_id' => $this->brand->getKey(), 'user_id' => $member->getKey()]);
    }
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2, buyerId: (string) $buyer->getKey());
    $scene['admissions'][0]->forceFill(['holder_user_id' => $holder->getKey()])->save();
    $scene['admissions'][1]->forceFill(['holder_user_id' => null, 'state' => 'issued'])->save();
    app(AssignPlaceToAdmission::class)->handle($scene['claim'], $scene['admissions'][0], $scene['places'][2]->id, AssignPlaceToAdmission::ACTOR_REGISTRANT, (string) $holder->getKey());
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'resources.book-on-behalf']);

    $this->actingAs($admin)->get(rowScreensAdminUrl("/events/{$scene['eventId']}/seating/unplaced"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/seating/Unplaced')
            ->has('rowTickets', 1)
            ->where('rowTickets.0.claimId', $scene['claim']->id)
            ->where('rowTickets.0.rowLabel', 'Reihe 1')
            ->where('rowTickets.0.buyerName', 'Berta Beispiel')
            ->where('rowTickets.0.people', 2)
            ->where('rowTickets.0.seatCount', 4)
            ->where('rowTickets.0.picked', 1)
            ->where('rowTickets.0.status', 'seated')
            ->where('rowTickets.0.tickets.0.holderName', 'Hans Halter')
            ->where('rowTickets.0.tickets.0.placeRef', 'A-03')
            ->where('rowTickets.0.tickets.1.holderName', null)
            ->where('rowTickets.0.tickets.1.placeRef', null));
});

it('says a row ticket held in a checkout, or waiting for its bank transfer with the due day', function (): void {
    $held = seatingRowTicket($this->brand, seats: 3, people: 0, confirm: false);
    ResourceBooking::withoutBrandScope()->where('claim_id', $held['claim']->id)->update(['hold_expires_at' => now()->addMinutes(20)]);
    $deferred = seatingRowTicket($this->brand, seats: 3, people: 0);
    // #614's projection: a bank transfer due yesterday.
    ResourceClaim::withoutBrandScope()->whereKey($deferred['claim']->id)->update([
        'awaiting' => 'bank_transfer',
        'awaiting_since' => now()->subDays(8),
        'settlement_due_on' => now()->subDay()->toDateString(),
    ]);
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources']);

    $this->actingAs($admin)->get(rowScreensAdminUrl("/events/{$held['eventId']}/seating/unplaced"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('rowTickets.0.status', 'held')
            ->whereNot('rowTickets.0.holdExpiresAt', null));

    $this->actingAs($admin)->get(rowScreensAdminUrl("/events/{$deferred['eventId']}/seating/unplaced"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('rowTickets.0.status', 'awaiting_transfer')
            ->where('rowTickets.0.dueOn', now()->subDay()->toDateString())
            ->where('rowTickets.0.overdue', true));
});

it('offers the organiser the empty rows large enough for the people, moves the row and swaps two holders', function (): void {
    rowScreensLedger();
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2, min: 4, max: 4);
    ['row' => $three] = seatingRowOfPlaces($scene['plan'], $scene['type'], 3, 'Reihe 2', prefix: 'B');
    ['row' => $taken, 'places' => $takenPlaces] = seatingRowOfPlaces($scene['plan'], $scene['type'], 4, 'Reihe 3', prefix: 'C');
    seatingOccupy($takenPlaces[0]);
    [, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'resources.book-on-behalf']);

    $this->actingAs($admin)->getJson(rowScreensAdminUrl("/seating/claims/{$scene['claim']->id}/row-targets"))
        ->assertOk()
        ->assertJsonCount(1, 'rows')
        ->assertJsonPath('rows.0.id', $three->id)
        ->assertJsonPath('rows.0.seatCount', 3)
        ->assertJsonPath('rows.0.fitsRange', false)
        ->assertJsonCount(3, 'rows.0.placeIds');

    $this->actingAs($admin)->post(rowScreensAdminUrl("/seating/claims/{$scene['claim']->id}/move"), ['seatRowId' => $three->id])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id)->seat_row_id)->toBe($three->id);

    $this->actingAs($admin)->post(rowScreensAdminUrl("/seating/claims/{$scene['claim']->id}/move"), ['seatRowId' => $taken->id])
        ->assertSessionHasErrors('seatRowId');

    $claim = ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id);
    [$first, $second] = $scene['admissions'];
    $placeIds = seatingClaimBookings($claim->id)->pluck('resource_id')->all();
    app(AssignPlaceToAdmission::class)->handle($claim, $first, $placeIds[0], AssignPlaceToAdmission::ACTOR_OPERATOR, null);
    app(AssignPlaceToAdmission::class)->handle($claim, $second, $placeIds[1], AssignPlaceToAdmission::ACTOR_OPERATOR, null);

    $this->actingAs($admin)->post(rowScreensAdminUrl("/seating/claims/{$claim->id}/swap"), ['firstAdmissionId' => $first->id, 'secondAdmissionId' => $second->id])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(ResourceBooking::withoutBrandScope()->where('admission_id', $first->id)->whereIn('state', BookingState::occupyingValues())->value('resource_id'))->toBe($placeIds[1]);
});

it('refuses the move targets and the move without book-on-behalf', function (): void {
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2);
    ['row' => $target] = seatingRowOfPlaces($scene['plan'], $scene['type'], 4, 'Reihe 2', prefix: 'B');
    [, $viewer] = seatingOperator(['platform.access-admin', 'resources.view-resources']);

    $this->actingAs($viewer)->getJson(rowScreensAdminUrl("/seating/claims/{$scene['claim']->id}/row-targets"))->assertForbidden();
    $this->actingAs($viewer)->post(rowScreensAdminUrl("/seating/claims/{$scene['claim']->id}/move"), ['seatRowId' => $target->id])->assertForbidden();
    $this->actingAs($viewer)->post(rowScreensAdminUrl("/seating/claims/{$scene['claim']->id}/swap"), ['firstAdmissionId' => $scene['admissions'][0]->id, 'secondAdmissionId' => $scene['admissions'][1]->id])->assertForbidden();
});

it('shows the buyer the row card and the "Change row" page, and switches the row on their post', function (): void {
    rowScreensLedger();
    $buyer = User::factory()->create();
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2, min: 4, max: 6, buyerId: (string) $buyer->getKey());
    ['row' => $target] = seatingRowOfPlaces($scene['plan'], $scene['type'], 5, 'Reihe 2', prefix: 'B');
    seatingRowOfPlaces($scene['plan'], $scene['type'], 8, 'Reihe 3', prefix: 'C');

    $this->actingAs($buyer);
    $summary = app(BuildSeatSummary::class)->handle($scene['registrationId']);

    expect($summary?->row?->label)->toBe('Reihe 1')
        ->and($summary->row->people)->toBe(2)
        ->and($summary->row->seatCount)->toBe(4)
        ->and($summary->row->mayChange)->toBeTrue();

    $this->get("/my/registrations/{$scene['registrationId']}/seat")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('seating/RowSwitch')
            ->where('mayChange', true)
            ->where('currentRow.label', 'Reihe 1')
            ->has('targets', 1)
            ->where('targets.0.id', $target->id));

    $this->post("/my/registrations/{$scene['registrationId']}/row", ['seatRowId' => $target->id])
        ->assertRedirect("/my/registrations/{$scene['registrationId']}/seat")
        ->assertSessionHasNoErrors();

    expect(ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id)->seat_row_id)->toBe($target->id);

    $stranger = User::factory()->create();
    $this->actingAs($stranger)->get("/my/registrations/{$scene['registrationId']}/seat")->assertNotFound();
    $this->actingAs($stranger)->post("/my/registrations/{$scene['registrationId']}/row", ['seatRowId' => $target->id])->assertNotFound();
});

it('opens the per-ticket picker on the row, and lets only the ticket\'s holder pick', function (): void {
    $buyer = User::factory()->create();
    $holder = User::factory()->create();
    $scene = seatingRowTicket($this->brand, seats: 3, people: 1, buyerId: (string) $buyer->getKey());
    $scene['admissions'][0]->forceFill(['holder_user_id' => $holder->getKey()])->save();
    $admissionId = $scene['admissions'][0]->id;

    $this->actingAs($holder)->get("/my/admissions/{$admissionId}/seat")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('seating/Pick')
            ->where('rowLabel', 'Reihe 1')
            ->where('rowPlanId', $scene['plan']->id)
            ->where('mayPick', true)
            ->where('availability.places.'.$scene['places'][0]->id, 'free'));

    $this->actingAs($buyer)->get("/my/admissions/{$admissionId}/seat")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('mayPick', false));

    $this->actingAs($buyer)->post("/my/admissions/{$admissionId}/seat", ['placeIds' => [$scene['places'][0]->id]])
        ->assertForbidden();

    $this->actingAs($holder)->post("/my/admissions/{$admissionId}/seat", ['placeIds' => [$scene['places'][1]->id]])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(seatingRowBindings($scene['claim']->id)['A-02'])->toBe($admissionId);
});

it('refuses the registration-level pick of a row ticket on the picker\'s post', function (): void {
    $buyer = User::factory()->create();
    $scene = seatingRowTicket($this->brand, seats: 3, people: 1, buyerId: (string) $buyer->getKey());

    $this->actingAs($buyer)->post("/my/registrations/{$scene['registrationId']}/seat", ['placeIds' => [$scene['places'][0]->id]])
        ->assertSessionHasErrors('placeIds');

    expect(seatingClaimBookings($scene['claim']->id)->whereNotNull('admission_id'))->toHaveCount(0);
});

it('keeps the buyer\'s switch closed before the tickets exist', function (): void {
    $buyer = User::factory()->create();
    $scene = seatingRowTicket($this->brand, seats: 3, people: 0, buyerId: (string) $buyer->getKey());

    $this->actingAs($buyer)->get("/my/registrations/{$scene['registrationId']}/seat")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('seating/RowSwitch')
            ->where('mayChange', false)
            ->where('refusal', 'You can change the row once your registration is confirmed.')
            ->has('targets', 0));
});
