<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Resources\Data\PlanDocumentData;
use Konventix\Resources\Data\PlanElementData;
use Konventix\Resources\Enums\ElementKind;
use Konventix\Resources\Support\PublicSeatplanDocument;

/**
 * The public subset of a plan document (D-RES-07): a whitelist by kind and by
 * field, pure — no query, no brand.
 *
 * @param  list<array<string, mixed>>  $raw
 */
function publicDocumentOf(array $raw): PlanDocumentData
{
    return app(PublicSeatplanDocument::class)->of(seatingDocument($raw));
}

it('keeps the kinds a visitor reads and drops an inactive station', function (): void {
    $zone = seatingZone();
    $place = seatingPlace((string) Str::ulid(), 'A-01', ['parentId' => $zone['id']]);
    $document = publicDocumentOf([
        $zone,
        $place,
        seatingRawElement('fixture', ['fixtureType' => 'table']),
        seatingRawElement('annotation', ['text' => 'Exit']),
        seatingStation('Open desk', ['active' => true]),
        seatingStation('Closed desk', ['active' => false]),
        seatingStation('Never said', ['active' => null]),
    ]);

    $kinds = array_map(fn (PlanElementData $e): string => $e->kind->value, $document->elements);

    expect($kinds)->toBe(['zone', 'place', 'fixture', 'annotation', 'station', 'station'])
        ->and(collect($document->elements)->where('kind', ElementKind::Station)->pluck('label')->all())->toBe(['Open desk', 'Never said']);
});

it('rebuilds each element from the fields the scene reads and nothing of the editor\'s own', function (): void {
    $group = seatingGroup(['locked' => true, 'originId' => (string) Str::ulid(), 'layer' => 'rows']);
    $place = seatingPlace((string) Str::ulid(), 'A-01', [
        'parentId' => $group['id'],
        'detached' => true,
        'blocked' => true,
        'accessible' => true,
        'locked' => true,
        'layer' => 'staff',
    ]);

    [$publicGroup, $publicPlace] = publicDocumentOf([$group, $place])->elements;

    expect($publicGroup->layout)->toBeNull()
        ->and($publicGroup->labelSchema)->toBeNull()
        ->and($publicGroup->locked)->toBeFalse()
        ->and($publicGroup->originId)->toBeNull()
        ->and($publicGroup->layer)->toBe('default')
        ->and($publicGroup->label)->toBe('A')
        ->and($publicPlace->id)->toBe($place['id'])
        ->and($publicPlace->ref)->toBe('A-01')
        ->and($publicPlace->resourceTypeId)->toBe($place['resourceTypeId'])
        ->and($publicPlace->parentId)->toBe($group['id'])
        ->and($publicPlace->blocked)->toBeTrue()
        ->and($publicPlace->accessible)->toBeTrue()
        ->and($publicPlace->detached)->toBeFalse()
        ->and($publicPlace->locked)->toBeFalse()
        ->and($publicPlace->layer)->toBe('default');
});

it('drops an element whose parent was dropped, at any depth', function (): void {
    $station = seatingStation('Closed desk', ['active' => false]);
    $note = seatingRawElement('annotation', ['text' => 'Under the desk', 'parentId' => $station['id']]);
    $nested = seatingRawElement('annotation', ['text' => 'Under the note', 'parentId' => $note['id']]);
    $loose = seatingRawElement('annotation', ['text' => 'Loose']);

    // Children listed before their parent: the document is not trusted to be ordered.
    $document = publicDocumentOf([$nested, $note, $station, $loose]);

    expect(collect($document->elements)->pluck('text')->all())->toBe(['Loose']);
});

it('keeps the schema and the order of the document', function (): void {
    $a = seatingRawElement('annotation', ['text' => 'First']);
    $b = seatingRawElement('annotation', ['text' => 'Second']);

    $document = publicDocumentOf([$a, $b]);

    expect($document->schema)->toBe(PlanDocumentData::SCHEMA)
        ->and(collect($document->elements)->pluck('text')->all())->toBe(['First', 'Second']);
});

it('leaves the rows out: no seatRows entry, no seatRowId on a place', function (): void {
    $row = seatingRawRow('Reihe 1', groupsOnly: true);
    $type = (string) Str::ulid();
    $document = app(PublicSeatplanDocument::class)->of(seatingRowDocument([
        seatingPlace($type, 'A-01', ['seatRowId' => $row['id']]),
        seatingPlace($type, 'A-02', ['seatRowId' => $row['id']]),
    ], [$row]));

    expect($document->seatRows)->toBe([])
        ->and(collect($document->elements)->map(fn (PlanElementData $element): ?string => $element->seatRowId)->filter()->all())->toBe([]);
});
