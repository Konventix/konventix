<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Data\PlanConflictData;
use Konventix\Resources\Data\PlanConflictResolutionData;
use Konventix\Resources\Data\PlanDocumentData;
use Konventix\Resources\Data\PlanSaveData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\ConflictReason;
use Konventix\Resources\Exceptions\PlanConflictException;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Planning\ValidatePlan;

/**
 * A booked row is never thinned (ADR-0090, design §4.3, invariant 7): a row
 * claim holds it, and a save that adds a place to it, takes one from it,
 * deletes the row, or deletes, blocks or recategorises one of its places is a
 * `row_booked` conflict — one per row, answered 422, with no `release`
 * resolution that would let it through. Label and groups-only never conflict.
 *
 * The claims here are factory rows (`ResourceClaimFactory::forRow()`): nothing
 * books a row yet in this slice, and the conflict reads the claim, not the
 * bookings.
 */

/**
 * A plan with one row of three places and a claim on it.
 *
 * @return array{plan: Plan, type: ResourceType, eventId: string, places: list<array<string, mixed>>, row: array{id: string, label: string, groupsOnly: bool}, claim: ResourceClaim}
 */
function seatingBookedRow(Brand $brand, ClaimState $state = ClaimState::Placed): array
{
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $saved = seatingSaveRow($plan, $type->id, count: 3, label: 'Reihe 3');
    $claim = seatingRowClaim($eventId, $saved['row']['id'], $state);

    return ['plan' => $plan, 'type' => $type, 'eventId' => $eventId, 'places' => $saved['places'], 'row' => $saved['row'], 'claim' => $claim];
}

/**
 * Saves `$document` and returns the conflict list the save was refused with.
 *
 * @param  list<PlanConflictResolutionData>  $resolutions
 * @return list<PlanConflictData>
 */
function seatingRowRefusal(Plan $plan, PlanDocumentData $document, array $resolutions = []): array
{
    try {
        seatingSave($plan, $document, $resolutions);
    } catch (PlanConflictException $e) {
        return $e->conflicts;
    }

    throw new RuntimeException('Expected PlanConflictException.');
}

it('refuses to take a place out of a booked row, and a release resolution does not help', function (): void {
    $s = seatingBookedRow($this->withBrand());
    [$a, $b, $c] = $s['places'];
    $document = seatingRowDocument([$a, $b, array_merge($c, ['seatRowId' => null])], [$s['row']]);

    $conflicts = seatingRowRefusal($s['plan'], $document);
    $resolved = seatingRowRefusal($s['plan'], $document, [new PlanConflictResolutionData(placeId: $c['id'], resolution: 'release')]);

    expect($conflicts)->toHaveCount(1)
        ->and($conflicts[0]->reason)->toBe(ConflictReason::RowBooked)
        ->and($conflicts[0]->rowId)->toBe($s['row']['id'])
        ->and($conflicts[0]->rowLabel)->toBe('Reihe 3')
        ->and($conflicts[0]->placeId)->toBe($c['id'])
        ->and($resolved)->toHaveCount(1)
        ->and($resolved[0]->reason)->toBe(ConflictReason::RowBooked)
        ->and($s['plan']->fresh()->version)->toBe(1)
        ->and(seatingPlaces($s['plan'])->get($c['id'])->seat_row_id)->toBe($s['row']['id']);
});

it('answers 422 with the reason row_booked', function (): void {
    $s = seatingBookedRow($this->withBrand());
    [$a, $b, $c] = $s['places'];

    try {
        seatingSave($s['plan'], seatingRowDocument([$a, $b], [$s['row']]));
        $this->fail('Expected PlanConflictException.');
    } catch (PlanConflictException $e) {
        $response = $e->render(request());

        expect($response->getStatusCode())->toBe(422)
            ->and($response->getData(true)['conflicts'][0]['reason'])->toBe('row_booked')
            ->and($response->getData(true)['conflicts'][0]['rowLabel'])->toBe('Reihe 3')
            ->and($response->getData(true)['message'])->toContain('row_booked');
    }
});

it('refuses to add a place to a booked row', function (): void {
    $s = seatingBookedRow($this->withBrand());
    $joiner = seatingPlace($s['type']->id, 'B-01', ['seatRowId' => $s['row']['id']]);

    $conflicts = seatingRowRefusal($s['plan'], seatingRowDocument([...$s['places'], $joiner], [$s['row']]));

    expect($conflicts)->toHaveCount(1)
        ->and($conflicts[0]->reason)->toBe(ConflictReason::RowBooked)
        ->and($conflicts[0]->placeId)->toBe($joiner['id'])
        ->and($conflicts[0]->ref)->toBe('B-01');
});

it('refuses to dissolve a booked row', function (): void {
    $s = seatingBookedRow($this->withBrand());
    $loose = array_map(fn (array $place): array => array_merge($place, ['seatRowId' => null]), $s['places']);

    $conflicts = seatingRowRefusal($s['plan'], seatingRowDocument($loose, []));

    expect($conflicts)->toHaveCount(1)
        ->and($conflicts[0]->reason)->toBe(ConflictReason::RowBooked)
        ->and(SeatRow::withoutBrandScope()->where('plan_id', $s['plan']->id)->count())->toBe(1);
});

it('refuses to delete, block or recategorise a place of a booked row', function (): void {
    $s = seatingBookedRow($this->withBrand());
    [$a, $b, $c] = $s['places'];
    $vip = seatingCategory($s['eventId'], 'vip');

    $deleted = seatingRowRefusal($s['plan'], seatingRowDocument([$a, $b], [$s['row']]));
    $blocked = seatingRowRefusal($s['plan'], seatingRowDocument([$a, $b, array_merge($c, ['blocked' => true])], [$s['row']]));
    $recategorised = seatingRowRefusal($s['plan'], seatingRowDocument([$a, $b, array_merge($c, ['resourceTypeId' => $vip->id])], [$s['row']]));

    expect($deleted[0]->reason)->toBe(ConflictReason::RowBooked)
        ->and($deleted[0]->placeId)->toBe($c['id'])
        ->and($blocked[0]->reason)->toBe(ConflictReason::RowBooked)
        ->and($blocked[0]->placeId)->toBe($c['id'])
        ->and($recategorised[0]->reason)->toBe(ConflictReason::RowBooked)
        ->and($recategorised[0]->placeId)->toBe($c['id']);
});

it('speaks for the places of a booked row: no release of its own, the booking stays', function (): void {
    $s = seatingBookedRow($this->withBrand());
    [$a, $b, $c] = $s['places'];
    $booking = seatingOccupy(seatingPlaces($s['plan'])->get($c['id']));
    $booking->forceFill(['claim_id' => $s['claim']->id])->save();

    $conflicts = seatingRowRefusal(
        $s['plan'],
        seatingRowDocument([$a, $b], [$s['row']]),
        [new PlanConflictResolutionData(placeId: $c['id'], resolution: 'release')],
    );

    expect($conflicts)->toHaveCount(1)
        ->and($conflicts[0]->reason)->toBe(ConflictReason::RowBooked)
        ->and($conflicts[0]->bookings)->toHaveCount(1)
        ->and($conflicts[0]->bookings[0]->bookingId)->toBe($booking->id)
        ->and($conflicts[0]->bookings[0]->claimId)->toBe($s['claim']->id)
        ->and($booking->fresh()->state)->toBe(BookingState::Confirmed)
        ->and(seatingPlaces($s['plan'])->get($c['id'])->deleted_at)->toBeNull();
});

it('lets a booked row\'s label and groups-only switch change, and the rest of the plan move on', function (): void {
    $s = seatingBookedRow($this->withBrand());
    $stranger = seatingPlace($s['type']->id, 'Z-01');
    seatingSave($s['plan'], seatingRowDocument([...$s['places'], $stranger], [$s['row']]));

    $renamed = array_merge($s['row'], ['label' => 'Clan Row', 'groupsOnly' => true]);
    $moved = array_merge($s['places'][0], ['x' => 9000, 'label' => 'First']);
    $result = seatingSave($s['plan'], seatingRowDocument([$moved, $s['places'][1], $s['places'][2], array_merge($stranger, ['blocked' => true])], [$renamed]));

    expect($result->version)->toBe(3)
        ->and(SeatRow::withoutBrandScope()->where('plan_id', $s['plan']->id)->firstOrFail()->label)->toBe('Clan Row')
        ->and(SeatRow::withoutBrandScope()->where('plan_id', $s['plan']->id)->firstOrFail()->groups_only)->toBeTrue()
        ->and(seatingPlaces($s['plan'])->get($stranger['id'])->blocked)->toBeTrue();
});

it('still lets a row be thinned once its claim is released, and still guards an unplaced claim', function (): void {
    $s = seatingBookedRow($this->withBrand(), ClaimState::Unplaced);
    [$a, $b, $c] = $s['places'];
    $thinned = seatingRowDocument([$a, $b, array_merge($c, ['seatRowId' => null])], [$s['row']]);

    // A hold that ran out leaves the claim `unplaced`; it may take the row
    // again (design §6.4), so the row stays guarded.
    expect(seatingRowRefusal($s['plan'], $thinned)[0]->reason)->toBe(ConflictReason::RowBooked);

    $s['claim']->forceFill(['state' => ClaimState::Released])->save();

    expect(seatingSave($s['plan'], $thinned)->version)->toBe(2)
        ->and(seatingPlaces($s['plan'])->get($c['id'])->seat_row_id)->toBeNull();
});

it('lets an empty row beside a booked one be thinned', function (): void {
    $s = seatingBookedRow($this->withBrand());
    $open = seatingRawRow('Reihe 4');
    $places = array_map(
        fn (int $i): array => seatingPlace($s['type']->id, sprintf('B-%02d', $i), ['seatRowId' => $open['id']]),
        [1, 2, 3],
    );
    seatingSave($s['plan'], seatingRowDocument([...$s['places'], ...$places], [$s['row'], $open]));

    $thinned = [...$s['places'], $places[0], $places[1], array_merge($places[2], ['seatRowId' => null])];

    expect(seatingSave($s['plan'], seatingRowDocument($thinned, [$s['row'], $open]))->version)->toBe(3)
        ->and(seatingPlaces($s['plan'])->get($places[2]['id'])->seat_row_id)->toBeNull();
});

it('names every booked row the save would change, one conflict each', function (): void {
    $s = seatingBookedRow($this->withBrand());
    $other = seatingRawRow('Reihe 4');
    $places = [
        seatingPlace($s['type']->id, 'B-01', ['seatRowId' => $other['id']]),
        seatingPlace($s['type']->id, 'B-02', ['seatRowId' => $other['id']]),
    ];
    seatingSave($s['plan'], seatingRowDocument([...$s['places'], ...$places], [$s['row'], $other]));
    seatingRowClaim($s['eventId'], $other['id']);

    $conflicts = seatingRowRefusal($s['plan'], seatingRowDocument([], []));

    expect($conflicts)->toHaveCount(2)
        ->and(collect($conflicts)->pluck('rowLabel')->sort()->values()->all())->toBe(['Reihe 3', 'Reihe 4'])
        ->and(collect($conflicts)->every(fn ($conflict): bool => $conflict->reason === ConflictReason::RowBooked))->toBeTrue();
});

it('returns the row_booked conflict from the dry run instead of throwing', function (): void {
    $s = seatingBookedRow($this->withBrand());
    [$a, $b] = $s['places'];

    $result = app(ValidatePlan::class)->dryRun(
        $s['plan'],
        new PlanSaveData(expectedVersion: $s['plan']->version, document: seatingRowDocument([$a, $b], [$s['row']]), resolutions: []),
    );

    expect($result->conflicts)->toHaveCount(1)
        ->and($result->conflicts[0]->reason)->toBe(ConflictReason::RowBooked)
        ->and($result->conflicts[0]->rowId)->toBe($s['row']['id']);
});

it('keeps an ordinary conflict as it was for a place outside any row', function (): void {
    $s = seatingBookedRow($this->withBrand());
    $stranger = seatingPlace($s['type']->id, 'Z-01');
    seatingSave($s['plan'], seatingRowDocument([...$s['places'], $stranger], [$s['row']]));
    seatingOccupy(seatingPlaces($s['plan'])->get($stranger['id']));

    $conflicts = seatingRowRefusal($s['plan'], seatingRowDocument($s['places'], [$s['row']]));

    expect($conflicts)->toHaveCount(1)
        ->and($conflicts[0]->reason)->toBe(ConflictReason::Deleted)
        ->and($conflicts[0]->rowId)->toBeNull();
});

it('releases nothing of a booked row when the same save also resolves an ordinary conflict', function (): void {
    $s = seatingBookedRow($this->withBrand());
    $stranger = seatingPlace($s['type']->id, 'Z-01');
    seatingSave($s['plan'], seatingRowDocument([...$s['places'], $stranger], [$s['row']]));
    $strangerBooking = seatingOccupy(seatingPlaces($s['plan'])->get($stranger['id']));
    [$a, $b] = $s['places'];

    $conflicts = seatingRowRefusal(
        $s['plan'],
        seatingRowDocument([$a, $b], [$s['row']]),
        [new PlanConflictResolutionData(placeId: $stranger['id'], resolution: 'release')],
    );

    expect(collect($conflicts)->pluck('reason')->all())->toEqualCanonicalizing([ConflictReason::Deleted, ConflictReason::RowBooked])
        ->and($strangerBooking->fresh()->state)->toBe(BookingState::Confirmed);
});

/*
 * The editor surface: the HTTP answers and the page's row states.
 */

it('answers the editor\'s save with 422 and the row_booked conflict, release resolution or not', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $category = ResourceType::factory()->forEvent($eventId)->create();
    [, $admin] = seatingEditorOperator(brand: $brand);
    [$plan, $placeIds, $groupId] = seatingEditorPlan($brand, $eventId, $category, places: 3);

    $row = seatingRawRow('Reihe 3');
    $document = seatingEditorDocument($groupId, $placeIds, $category->getKey())->toArray();

    foreach ($document['elements'] as $index => $element) {
        if ($element['kind'] === 'place') {
            $document['elements'][$index]['seatRowId'] = $row['id'];
        }
    }

    $document['seatRows'] = [$row];
    seatingSave($plan, PlanDocumentData::from($document));
    seatingRowClaim($eventId, $row['id']);
    $plan->refresh();

    $thinned = $document;
    $thinned['elements'] = array_values(array_filter($document['elements'], fn (array $element): bool => $element['id'] !== $placeIds[2]));
    $url = "http://admin.seating-editor.test/admin/plans/{$plan->getKey()}";

    foreach ([[], [['placeId' => $placeIds[2], 'resolution' => 'release']]] as $resolutions) {
        $this->actingAs($admin)
            ->putJson($url, ['expectedVersion' => $plan->version, 'document' => $thinned, 'resolutions' => $resolutions])
            ->assertStatus(422)
            ->assertJsonPath('conflicts.0.reason', 'row_booked')
            ->assertJsonPath('conflicts.0.rowLabel', 'Reihe 3')
            ->assertJsonPath('errors.conflicts.0.reason', 'row_booked');
    }

    $this->actingAs($admin)
        ->postJson("{$url}/validate", ['expectedVersion' => $plan->version, 'document' => $thinned, 'resolutions' => []])
        ->assertOk()
        ->assertJsonPath('conflicts.0.reason', 'row_booked');
});

it('tells the editor which rows a claim holds and by whom', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $category = ResourceType::factory()->forEvent($eventId)->create();
    [, $admin] = seatingEditorOperator(brand: $brand);
    [$plan, $placeIds, $groupId] = seatingEditorPlan($brand, $eventId, $category, places: 4);

    $held = seatingRawRow('Reihe 1');
    $booked = seatingRawRow('Reihe 2');
    $empty = seatingRawRow('Reihe 3');
    $document = seatingEditorDocument($groupId, $placeIds, $category->getKey())->toArray();
    $rowOf = [$held['id'], $held['id'], $booked['id'], $booked['id']];
    $index = 0;

    foreach ($document['elements'] as $at => $element) {
        if ($element['kind'] === 'place') {
            $document['elements'][$at]['seatRowId'] = $rowOf[$index++];
        }
    }

    // A row that no claim holds is simply absent from the states; this one
    // has no claim and, with no places, is not even in the document.
    $document['seatRows'] = [$held, $booked];
    seatingSave($plan, PlanDocumentData::from($document));

    $heldClaim = seatingRowClaim($eventId, $held['id']);
    $bookedClaim = seatingRowClaim($eventId, $booked['id']);
    $bookedClaim->forceFill(['group_name' => 'Clan X'])->save();
    $window = seatingWindow($eventId, $brand->getKey());
    $places = seatingPlaces($plan);
    seatingBooking($places->get($placeIds[0]), $window, $heldClaim->registration_id, $heldClaim, BookingState::Held);
    seatingBooking($places->get($placeIds[2]), $window, $bookedClaim->registration_id, $bookedClaim, BookingState::Confirmed);

    $this->actingAs($admin)
        ->get("http://admin.seating-editor.test/admin/plans/{$plan->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/plans/Edit')
            ->where('editor.plan.document.seatRows.0.label', 'Reihe 1')
            ->where("editor.rowStates.{$held['id']}.state", 'held')
            ->where("editor.rowStates.{$held['id']}.claimId", $heldClaim->id)
            ->where("editor.rowStates.{$held['id']}.registrationId", $heldClaim->registration_id)
            ->where("editor.rowStates.{$booked['id']}.state", 'booked')
            ->where("editor.rowStates.{$booked['id']}.groupName", 'Clan X')
            ->missing("editor.rowStates.{$empty['id']}"));
});
