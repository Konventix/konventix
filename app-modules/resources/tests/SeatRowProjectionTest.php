<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Resources\Actions\ExportPlan;
use Konventix\Resources\Actions\ImportPlan;
use Konventix\Resources\Data\PlanDocumentData;
use Konventix\Resources\Data\PlanSaveData;
use Konventix\Resources\Enums\PlanWarningCode;
use Konventix\Resources\Events\PlanSaved;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Planning\ValidatePlan;
use Konventix\Resources\Plans\PlanCanonicalJson;
use Konventix\Resources\Plans\SeatRowProjector;

/**
 * Rows in the plan (ADR-0090, D-RES-09, D-RES-11, design §4.1 to §4.3): a
 * `seatRows` entry of the document and the places that name it through
 * `seatRowId`, projected by `SavePlan` into `resource_seat_rows` and the two
 * columns on `resources`; the structural rules of `PlanInvariants`, the two
 * non-blocking warnings, and the document's canonical round trip. The
 * conflicts of a booked row are SeatRowConflictTest.php. Helpers
 * (`seatingRawRow()`, `seatingRowDocument()`, `seatingSaveRow()`) live in
 * Helpers.php.
 */

/**
 * The plan's row projections, soft-deleted ones included, keyed by id.
 *
 * @return Collection<string, SeatRow>
 */
function seatingRows(Plan $plan): Collection
{
    /** @var Collection<string, SeatRow> $rows */
    $rows = SeatRow::withoutBrandScope()->withTrashed()->where('plan_id', $plan->id)->get()->keyBy('id');

    return $rows;
}

it('projects a row with its label, switch, seat count and the plan\'s ids', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $saved = seatingSaveRow($plan, $type->id, count: 4, label: 'Reihe 3', groupsOnly: true);
    $row = seatingRows($plan)->get($saved['row']['id']);

    expect($row)->not->toBeNull()
        ->and($row->label)->toBe('Reihe 3')
        ->and($row->groups_only)->toBeTrue()
        ->and($row->seat_count)->toBe(4)
        ->and($row->plan_id)->toBe($plan->id)
        ->and($row->event_id)->toBe($eventId)
        ->and($row->brand_id)->toBe($brand->id)
        ->and($row->deleted_at)->toBeNull();
});

it('gives each place of a row its row and a 1-based position in the natural order of its ref', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $row = seatingRawRow('Reihe 1');
    $ten = seatingPlace($type->id, 'A-10', ['seatRowId' => $row['id']]);
    $two = seatingPlace($type->id, 'A-2', ['seatRowId' => $row['id']]);
    $one = seatingPlace($type->id, 'A-1', ['seatRowId' => $row['id']]);
    $loose = seatingPlace($type->id, 'B-1');
    seatingSave($plan, seatingRowDocument([$ten, $two, $one, $loose], [$row]));

    $places = seatingPlaces($plan);

    expect($places->get($one['id'])->seat_row_position)->toBe(1)
        ->and($places->get($two['id'])->seat_row_position)->toBe(2)
        ->and($places->get($ten['id'])->seat_row_position)->toBe(3)
        ->and($places->get($ten['id'])->seat_row_id)->toBe($row['id'])
        ->and($places->get($loose['id'])->seat_row_id)->toBeNull()
        ->and($places->get($loose['id'])->seat_row_position)->toBeNull();
});

it('orders by ref, then label, then id, and a missing digit run first', function (): void {
    $type = (string) Str::ulid();
    $row = seatingRawRow('R');
    $document = seatingRowDocument([
        seatingPlace($type, 'Z-3', ['id' => '01HZZZZZZZZZZZZZZZZZZZZZZ3', 'seatRowId' => $row['id']]),
        seatingPlace($type, 'Z-03', ['id' => '01HZZZZZZZZZZZZZZZZZZZZZZ2', 'seatRowId' => $row['id']]),
        seatingPlace($type, 'Z', ['id' => '01HZZZZZZZZZZZZZZZZZZZZZZ1', 'seatRowId' => $row['id']]),
        seatingPlace($type, 'Y-9', ['id' => '01HZZZZZZZZZZZZZZZZZZZZZZ4', 'seatRowId' => $row['id']]),
        seatingRawElement('place', ['id' => '01HZZZZZZZZZZZZZZZZZZZZZZ5', 'ref' => null, 'label' => 'Y-10', 'resourceTypeId' => $type, 'seatRowId' => $row['id']]),
    ], [$row]);

    $positions = SeatRowProjector::positions($document);

    // "Y-9" < "Y-10" (the run is a number), then the "Z" without a run, then
    // "Z-03" before "Z-3" (equal runs fall back to the whole key).
    expect(collect($positions)->sortBy('position')->keys()->all())->toBe([
        '01HZZZZZZZZZZZZZZZZZZZZZZ4',
        '01HZZZZZZZZZZZZZZZZZZZZZZ5',
        '01HZZZZZZZZZZZZZZZZZZZZZZ1',
        '01HZZZZZZZZZZZZZZZZZZZZZZ2',
        '01HZZZZZZZZZZZZZZZZZZZZZZ3',
    ]);
});

it('keeps a place in at most one row: moving it empties its old row\'s count', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $first = seatingRawRow('Reihe 1');
    $second = seatingRawRow('Reihe 2');
    $a = seatingPlace($type->id, 'A-01', ['seatRowId' => $first['id']]);
    $b = seatingPlace($type->id, 'A-02', ['seatRowId' => $first['id']]);
    $c = seatingPlace($type->id, 'A-03', ['seatRowId' => $first['id']]);
    $d = seatingPlace($type->id, 'B-01', ['seatRowId' => $second['id']]);
    $e = seatingPlace($type->id, 'B-02', ['seatRowId' => $second['id']]);
    seatingSave($plan, seatingRowDocument([$a, $b, $c, $d, $e], [$first, $second]));

    $moved = array_merge($c, ['seatRowId' => $second['id']]);
    seatingSave($plan, seatingRowDocument([$a, $b, $moved, $d, $e], [$first, $second]));

    $rows = seatingRows($plan);

    expect($rows->get($first['id'])->seat_count)->toBe(2)
        ->and($rows->get($second['id'])->seat_count)->toBe(3)
        ->and(seatingPlaces($plan)->get($c['id'])->seat_row_id)->toBe($second['id'])
        // "A-03" sorts after "B-01"? No: "A-" < "B-", so it is first of the three.
        ->and(seatingPlaces($plan)->get($c['id'])->seat_row_position)->toBe(1)
        ->and(seatingPlaces($plan)->get($d['id'])->seat_row_position)->toBe(2);
});

it('reports the places whose row or position changed in PlanSaved and the result', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $saved = seatingSaveRow($plan, $type->id, count: 3);
    [$a, $b, $c] = $saved['places'];
    $stranger = seatingPlace($type->id, 'B-01');
    seatingSave($plan, seatingRowDocument([$a, $b, $c, $stranger], [$saved['row']]));

    Event::fake([PlanSaved::class]);

    // The new place sorts first, so every member's position shifts; the
    // stranger joins the row; nothing else about any place changed.
    $joiner = array_merge($stranger, ['seatRowId' => $saved['row']['id'], 'ref' => 'A-00', 'label' => 'A-00']);
    $result = seatingSave($plan, seatingRowDocument([$a, $b, $c, $joiner], [$saved['row']]));

    expect($result->changedPlaceIds)->toEqualCanonicalizing([$a['id'], $b['id'], $c['id'], $stranger['id']]);

    Event::assertDispatched(PlanSaved::class, fn (PlanSaved $event): bool => count($event->changedPlaceIds) === 4);

    // Renaming the row or flipping the switch changes no place.
    $renamed = array_merge($saved['row'], ['label' => 'Reihe A', 'groupsOnly' => true]);
    $quiet = seatingSave($plan, seatingRowDocument([$a, $b, $c, $joiner], [$renamed]));

    expect($quiet->changedPlaceIds)->toBe([]);
});

it('soft-deletes a row that left the document, clears its places, and restores it by id', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $saved = seatingSaveRow($plan, $type->id, count: 2, label: 'Reihe 1');
    $loose = array_map(fn (array $place): array => array_merge($place, ['seatRowId' => null]), $saved['places']);
    seatingSave($plan, seatingRowDocument($loose, []));

    $row = seatingRows($plan)->get($saved['row']['id']);

    expect($row->deleted_at)->not->toBeNull()
        ->and(SeatRow::withoutBrandScope()->where('plan_id', $plan->id)->count())->toBe(0)
        ->and(seatingPlaces($plan)->pluck('seat_row_id')->filter()->all())->toBe([]);

    // The same id again: the row is back, not a second one.
    seatingSave($plan, seatingRowDocument($saved['places'], [$saved['row']]));

    expect(seatingRows($plan))->toHaveCount(1)
        ->and(seatingRows($plan)->get($saved['row']['id'])->deleted_at)->toBeNull()
        ->and(seatingRows($plan)->get($saved['row']['id'])->seat_count)->toBe(2);
});

it('lets two rows swap labels in one save, and a new row take a dissolved row\'s label', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $first = seatingRawRow('Reihe 1');
    $second = seatingRawRow('Reihe 2');
    $places = [
        seatingPlace($type->id, 'A-01', ['seatRowId' => $first['id']]),
        seatingPlace($type->id, 'A-02', ['seatRowId' => $first['id']]),
        seatingPlace($type->id, 'B-01', ['seatRowId' => $second['id']]),
        seatingPlace($type->id, 'B-02', ['seatRowId' => $second['id']]),
    ];
    seatingSave($plan, seatingRowDocument($places, [$first, $second]));

    seatingSave($plan, seatingRowDocument($places, [
        array_merge($first, ['label' => 'reihe 2']),
        array_merge($second, ['label' => 'REIHE 1']),
    ]));

    expect(seatingRows($plan)->get($first['id'])->label)->toBe('reihe 2')
        ->and(seatingRows($plan)->get($second['id'])->label)->toBe('REIHE 1');

    // Row "Reihe 1" is dissolved; a brand-new row takes the label at once.
    $fresh = seatingRawRow('Reihe 1');
    $reassigned = array_map(fn (array $place): array => array_merge($place, ['seatRowId' => $fresh['id']]), array_slice($places, 2));
    $dissolved = array_map(fn (array $place): array => array_merge($place, ['seatRowId' => null]), array_slice($places, 0, 2));
    seatingSave($plan, seatingRowDocument([...$dissolved, ...$reassigned], [$fresh]));

    expect(seatingRows($plan)->get($fresh['id'])->label)->toBe('Reihe 1')
        ->and(seatingRows($plan)->get($fresh['id'])->deleted_at)->toBeNull();
});

it('refuses a row id that belongs to another plan', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $other = seatingPlan($eventId);
    $plan = seatingPlan($eventId);

    $saved = seatingSaveRow($other, $type->id, count: 2);
    $places = [
        seatingPlace($type->id, 'C-01', ['seatRowId' => $saved['row']['id']]),
        seatingPlace($type->id, 'C-02', ['seatRowId' => $saved['row']['id']]),
    ];

    try {
        seatingSave($plan, seatingRowDocument($places, [$saved['row']]));
        $this->fail('Expected ValidationException.');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toBe(['document.seatRows.0.id']);
    }

    expect($plan->fresh()->version)->toBe(0)
        ->and(seatingRows($plan))->toHaveCount(0);
});

/*
 * Invariants (design §4.3): the server's rules, keyed `document.seatRows.<i>.<field>`
 * for the row and `document.elements.<i>.seatRowId` for the place. invariants.test.ts
 * holds the same rules for the client.
 */

it('refuses a place that names a row the document does not have', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $place = seatingPlace($type->id, 'A-01', ['seatRowId' => (string) Str::ulid()]);

    expect(fn () => seatingSave($plan, seatingRowDocument([$place], [])))
        ->toThrow(fn (ValidationException $e): bool => array_keys($e->errors()) === ['document.elements.0.seatRowId']);
});

it('refuses a row with fewer than two places', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $row = seatingRawRow('Reihe 1');
    $lonely = seatingPlace($type->id, 'A-01', ['seatRowId' => $row['id']]);
    $empty = seatingRawRow('Reihe 2');

    try {
        seatingSave($plan, seatingRowDocument([$lonely], [$row, $empty]));
        $this->fail('Expected ValidationException.');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toBe(['document.seatRows.0.places', 'document.seatRows.1.places']);
    }
});

it('refuses two rows with the same label, ignoring case and surrounding space', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $first = seatingRawRow('Reihe 1');
    $second = seatingRawRow('  REIHE 1 ');
    $places = [
        seatingPlace($type->id, 'A-01', ['seatRowId' => $first['id']]),
        seatingPlace($type->id, 'A-02', ['seatRowId' => $first['id']]),
        seatingPlace($type->id, 'B-01', ['seatRowId' => $second['id']]),
        seatingPlace($type->id, 'B-02', ['seatRowId' => $second['id']]),
    ];

    try {
        seatingSave($plan, seatingRowDocument($places, [$first, $second]));
        $this->fail('Expected ValidationException.');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toBe(['document.seatRows.1.label']);
    }
});

it('refuses a blank label, an overlong label and a repeated row id', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $row = seatingRawRow('Reihe 1');
    $places = [
        seatingPlace($type->id, 'A-01', ['seatRowId' => $row['id']]),
        seatingPlace($type->id, 'A-02', ['seatRowId' => $row['id']]),
    ];

    // Whitespace is shape-valid and structurally blank; 41 characters never get that far.
    expect(fn () => seatingSave($plan, seatingRowDocument($places, [array_merge($row, ['label' => '   '])])))
        ->toThrow(fn (ValidationException $e): bool => array_keys($e->errors()) === ['document.seatRows.0.label']);

    expect(fn () => PlanDocumentData::validateAndCreate([...seatingRawDocument($places), 'seatRows' => [array_merge($row, ['label' => str_repeat('x', 41)])]]))
        ->toThrow(ValidationException::class);

    expect(fn () => PlanDocumentData::validateAndCreate([...seatingRawDocument($places), 'seatRows' => [array_merge($row, ['label' => ''])]]))
        ->toThrow(ValidationException::class);

    expect(fn () => seatingSave($plan, seatingRowDocument($places, [$row, array_merge($row, ['label' => 'Other'])])))
        ->toThrow(fn (ValidationException $e): bool => array_key_exists('document.seatRows.1.id', $e->errors()));
});

it('refuses a seatRowId on anything but a place', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $row = seatingRawRow('Reihe 1');
    $places = [
        seatingPlace($type->id, 'A-01', ['seatRowId' => $row['id']]),
        seatingPlace($type->id, 'A-02', ['seatRowId' => $row['id']]),
    ];
    $zone = seatingZone(['seatRowId' => $row['id']]);

    expect(fn () => seatingSave($plan, seatingRowDocument([$zone, ...$places], [$row])))
        ->toThrow(fn (ValidationException $e): bool => array_keys($e->errors()) === ['document.elements.0.seatRowId']);
});

it('accepts a document without rows exactly as before, and a place in a group and a row', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $group = seatingGroup();
    $row = seatingRawRow('Reihe 1');
    $places = [
        seatingPlace($type->id, 'A-01', ['parentId' => $group['id'], 'seatRowId' => $row['id']]),
        seatingPlace($type->id, 'A-02', ['parentId' => $group['id'], 'seatRowId' => $row['id']]),
        seatingPlace($type->id, 'A-03', ['parentId' => $group['id']]),
    ];

    seatingSave($plan, seatingDocument([$group, ...array_map(fn (array $place): array => array_merge($place, ['seatRowId' => null]), $places)]));
    expect(seatingRows($plan))->toHaveCount(0);

    seatingSave($plan, seatingRowDocument([$group, ...$places], [$row]));

    $rows = seatingPlaces($plan);

    expect($rows->get($places[0]['id'])->group_id)->toBe($group['id'])
        ->and($rows->get($places[0]['id'])->seat_row_id)->toBe($row['id'])
        ->and($rows->get($places[2]['id'])->seat_row_id)->toBeNull();
});

/*
 * Warnings (design §4.3): non-blocking, on the save and on the dry run.
 */

it('warns about a row that mixes categories, and still saves', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $standard = seatingCategory($eventId);
    $vip = seatingCategory($eventId, 'vip');
    $plan = seatingPlan($eventId);

    $row = seatingRawRow('Reihe 1');
    $a = seatingPlace($standard->id, 'A-01', ['seatRowId' => $row['id']]);
    $b = seatingPlace($vip->id, 'A-02', ['seatRowId' => $row['id']]);

    $result = seatingSave($plan, seatingRowDocument([$a, $b], [$row]));

    expect($result->version)->toBe(1)
        ->and($result->warnings)->toHaveCount(1)
        ->and($result->warnings[0]->code)->toBe(PlanWarningCode::RowMixedCategories)
        ->and($result->warnings[0]->placeIds)->toEqualCanonicalizing([$a['id'], $b['id']]);
});

it('warns about singles already seated in a groups-only row, and they stay', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $saved = seatingSaveRow($plan, $type->id, count: 3);
    $booking = seatingOccupy(seatingPlaces($plan)->get($saved['places'][1]['id']));

    $groupsOnly = array_merge($saved['row'], ['groupsOnly' => true]);
    $document = seatingRowDocument($saved['places'], [$groupsOnly]);
    $dryRun = app(ValidatePlan::class)->dryRun($plan, new PlanSaveData(expectedVersion: $plan->version, document: $document, resolutions: []));
    $result = seatingSave($plan, $document);

    expect($dryRun->conflicts)->toBe([])
        ->and($dryRun->warnings)->toHaveCount(1)
        ->and($dryRun->warnings[0]->code)->toBe(PlanWarningCode::RowGroupsOnlyOccupied)
        ->and($dryRun->warnings[0]->placeIds)->toBe([$saved['places'][1]['id']])
        ->and($result->warnings[0]->code)->toBe(PlanWarningCode::RowGroupsOnlyOccupied)
        ->and($booking->fresh()->state->value)->toBe('confirmed')
        ->and(seatingRows($plan)->get($saved['row']['id'])->groups_only)->toBeTrue();
});

it('does not count a row claim\'s own bookings as singles', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $saved = seatingSaveRow($plan, $type->id, count: 2);
    $claim = seatingRowClaim($eventId, $saved['row']['id']);
    $booking = seatingOccupy(seatingPlaces($plan)->get($saved['places'][0]['id']));
    $booking->forceFill(['claim_id' => $claim->id])->save();

    $groupsOnly = array_merge($saved['row'], ['groupsOnly' => true]);
    $result = seatingSave($plan, seatingRowDocument($saved['places'], [$groupsOnly]));

    expect($result->warnings)->toBe([]);
});

/*
 * The document (design §4.1): additive to konventix.plan/v1, lossless through
 * the canonical export and an import of it.
 */

it('loads and saves a plan with rows losslessly: the export is canonical and stable', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $saved = seatingSaveRow($plan, $type->id, count: 3, label: 'Reihe 3', groupsOnly: true);
    $second = seatingRawRow('Reihe 4');
    $more = [
        seatingPlace($type->id, 'B-01', ['seatRowId' => $second['id']]),
        seatingPlace($type->id, 'B-02', ['seatRowId' => $second['id']]),
    ];
    seatingSave($plan, seatingRowDocument([...$saved['places'], ...$more], [$second, $saved['row']]));

    $json = app(ExportPlan::class)->handle($plan);
    $decoded = PlanCanonicalJson::decode($json);

    expect($decoded['schema'])->toBe('konventix.plan/v1')
        // Rows ordered by id, like the elements.
        ->and(collect($decoded['seatRows'])->pluck('id')->all())->toBe(collect([$saved['row']['id'], $second['id']])->sort()->values()->all())
        ->and(collect($decoded['seatRows'])->firstWhere('id', $saved['row']['id']))->toBe(['groupsOnly' => true, 'id' => $saved['row']['id'], 'label' => 'Reihe 3'])
        ->and(collect($decoded['elements'])->firstWhere('id', $saved['places'][0]['id'])['seatRowId'])->toBe($saved['row']['id']);

    // Importing the export into the same plan changes nothing about the rows,
    // and exporting again is byte-identical.
    $before = seatingRows($plan)->map(fn (SeatRow $row): array => $row->only(['label', 'groups_only', 'seat_count']))->all();
    app(ImportPlan::class)->handle($plan->refresh(), $decoded, null);

    expect(app(ExportPlan::class)->handle($plan->refresh()))->toBe($json)
        ->and(seatingRows($plan)->map(fn (SeatRow $row): array => $row->only(['label', 'groups_only', 'seat_count']))->all())->toBe($before)
        ->and($plan->fresh()->document->seatRows)->toHaveCount(2)
        ->and($plan->fresh()->document->elements[0]->seatRowId)->not->toBeNull();
});

it('reads a document written before rows existed', function (): void {
    $type = (string) Str::ulid();
    $legacy = seatingRawDocument([seatingPlace($type, 'A-01')]);

    $document = PlanDocumentData::validateAndCreate($legacy);

    expect($document->seatRows)->toBe([])
        ->and($document->elements[0]->seatRowId)->toBeNull();
});
