<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Resources\Actions\ExportPlan;
use Konventix\Resources\Actions\ImportPlan;
use Konventix\Resources\Data\PlanDocumentData;
use Konventix\Resources\Enums\CapacityMode;
use Konventix\Resources\Enums\ElementKind;
use Konventix\Resources\Enums\StationType;
use Konventix\Resources\Models\Station;
use Konventix\Resources\Plans\PlanCanonicalJson;
use Konventix\Resources\Plans\PlanInvariants;

/**
 * The `station` element in the plan document (ADR-0086): additive to
 * `konventix.plan/v1`, so shape validation, the structural rules and the
 * export/import round trip all have to hold for stations — and keep holding
 * for a document written before stations existed.
 */
it('accepts a station and reads its type, active flag and heading from the document', function (): void {
    $station = seatingStation('Welcome desk', ['stationType' => 'checkin', 'rotation' => 270]);

    $document = PlanDocumentData::validateAndCreate(seatingRawDocument([$station]));
    $element = $document->elements[0];

    expect($element->kind)->toBe(ElementKind::Station)
        ->and($element->label)->toBe('Welcome desk')
        ->and($element->stationType)->toBe(StationType::Checkin)
        ->and($element->active)->toBeTrue()
        ->and($element->rotation)->toBe(270.0)
        ->and($element->shape->type->value)->toBe('point')
        ->and(PlanInvariants::check($document, []))->toBe([]);
});

it('accepts every station type and refuses one it does not know', function (): void {
    foreach (StationType::cases() as $type) {
        $document = PlanDocumentData::validateAndCreate(seatingRawDocument([seatingStation($type->value, ['stationType' => $type->value])]));

        expect($document->elements[0]->stationType)->toBe($type);
    }

    expect(fn () => PlanDocumentData::validateAndCreate(seatingRawDocument([seatingStation('Sauna', ['stationType' => 'sauna'])])))
        ->toThrow(ValidationException::class);
});

it('reports a station without a name, without a type and with a shape that is not a point', function (): void {
    $nameless = seatingStation('  ', ['stationType' => 'checkin']);
    $typeless = seatingStation('Desk', ['stationType' => null]);
    $boxed = seatingStation('Box', ['shape' => ['type' => 'rect', 'w' => 800, 'h' => 800, 'radius' => null, 'rx' => null, 'ry' => null, 'points' => null]]);

    $violations = PlanInvariants::check(PlanDocumentData::from(seatingRawDocument([$nameless, $typeless, $boxed])), []);

    expect($violations)->toBe([
        ['path' => 'document.elements.0.label', 'message' => 'A station needs a name.'],
        ['path' => 'document.elements.1.stationType', 'message' => 'A station needs a type.'],
        ['path' => 'document.elements.2.shape.type', 'message' => 'A station is a single point.'],
    ]);
});

it('allows a station at the root and in a zone, and nowhere else', function (): void {
    $zone = seatingZone();
    $group = seatingGroup();
    $root = seatingStation('Root');
    $inZone = seatingStation('In zone', ['parentId' => $zone['id']]);
    $inGroup = seatingStation('In group', ['parentId' => $group['id']]);
    $note = seatingRawElement('annotation', ['parentId' => $root['id'], 'text' => 'Ask here']);

    $violations = PlanInvariants::check(PlanDocumentData::from(seatingRawDocument([$zone, $group, $root, $inZone, $inGroup, $note])), []);

    expect($violations)->toBe([
        ['path' => 'document.elements.4.parentId', 'message' => 'A station may not be placed inside a group.'],
    ]);
});

it('refuses a station nested in a station, in a place or in a fixture', function (): void {
    $type = (string) Str::ulid();
    $outer = seatingStation('Outer');
    $inner = seatingStation('Inner', ['parentId' => $outer['id']]);
    $place = seatingPlace($type, 'A-01');
    $under = seatingStation('Under place', ['parentId' => $place['id']]);
    $fixture = seatingRawElement('fixture', ['fixtureType' => 'table']);
    $onTable = seatingStation('On table', ['parentId' => $fixture['id']]);

    $violations = PlanInvariants::check(
        PlanDocumentData::from(seatingRawDocument([$outer, $inner, $place, $under, $fixture, $onTable])),
        [$type => CapacityMode::Unit],
    );

    expect(array_column($violations, 'path'))->toBe([
        'document.elements.1.parentId',
        'document.elements.3.parentId',
        'document.elements.5.parentId',
    ]);
});

it('imports a document written before stations existed unchanged and exports it with the two new keys', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $place = seatingPlace($type->id, 'A-01');
    unset($place['stationType'], $place['active']);
    $legacy = seatingRawDocument([$place]);

    expect(array_key_exists('stationType', $legacy['elements'][0]))->toBeFalse();

    $result = app(ImportPlan::class)->handle($plan, $legacy, null);
    $exported = json_decode(app(ExportPlan::class)->handle($plan->fresh()), true, 512, JSON_THROW_ON_ERROR);

    expect($result->version)->toBe(1)
        ->and(seatingPlaces($plan))->toHaveCount(1)
        ->and(Station::withoutBrandScope()->where('plan_id', $plan->id)->count())->toBe(0)
        ->and($exported['elements'][0]['stationType'])->toBeNull()
        ->and($exported['elements'][0]['active'])->toBeNull();
});

it('round-trips a document with stations through export and import', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);

    $zone = seatingZone(['x' => 2000, 'y' => 1000, 'rotation' => 90]);
    $desk = seatingStation('Welcome desk', ['stationType' => 'checkin', 'parentId' => $zone['id'], 'x' => 500, 'y' => 700, 'rotation' => 180]);
    $pickup = seatingStation('Goods pickup', ['stationType' => 'pickup', 'active' => false, 'x' => 9000, 'y' => 3000, 'rotation' => 45.5]);
    seatingSave($plan, seatingDocument([$zone, $desk, $pickup, seatingPlace($type->id, 'A-01', ['x' => 4000])]));

    $json = app(ExportPlan::class)->handle($plan);
    $decoded = PlanCanonicalJson::decode($json);
    $byId = collect($decoded['elements'])->keyBy('id');

    expect($byId[$desk['id']])->toMatchArray(['kind' => 'station', 'label' => 'Welcome desk', 'stationType' => 'checkin', 'active' => true, 'rotation' => 180])
        ->and($byId[$pickup['id']])->toMatchArray(['kind' => 'station', 'stationType' => 'pickup', 'active' => false, 'rotation' => 45.5]);

    $before = Station::withoutBrandScope()->where('plan_id', $plan->id)->orderBy('id')->get()
        ->map(fn (Station $station): array => $station->only(['id', 'name', 'type', 'x_mm', 'y_mm', 'heading_degrees', 'active']))
        ->all();

    // The plan is emptied (the stations are soft-deleted), then the export comes back.
    seatingSave($plan, seatingDocument([]));
    expect(Station::withoutBrandScope()->where('plan_id', $plan->id)->count())->toBe(0);

    app(ImportPlan::class)->handle($plan->fresh(), $decoded, null);

    $after = Station::withoutBrandScope()->where('plan_id', $plan->id)->orderBy('id')->get()
        ->map(fn (Station $station): array => $station->only(['id', 'name', 'type', 'x_mm', 'y_mm', 'heading_degrees', 'active']))
        ->all();

    expect($after)->toBe($before)
        ->and($after)->toHaveCount(2)
        ->and(app(ExportPlan::class)->handle($plan->fresh()))->toBe($json);
});
