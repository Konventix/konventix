<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\ExternalReferences\ExternalReferenceConflict;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Models\ExternalReference;

it('creates once and returns the same entity on every later claim', function (): void {
    $refs = app(ExternalReferences::class);
    $calls = 0;
    $create = function () use (&$calls): string {
        $calls++;

        return '01JTESTENTITY0000000000001';
    };

    $first = $refs->claim('eventula', 'identity.account', 'user:973', null, $create);
    $second = $refs->claim('eventula', 'identity.account', 'user:973', null, $create);

    expect($first->created)->toBeTrue()
        ->and($second->created)->toBeFalse()
        ->and($second->id)->toBe($first->id)
        ->and($calls)->toBe(1);
});

it('keeps references apart per source, type and brand', function (): void {
    $refs = app(ExternalReferences::class);

    $refs->record('eventula', 'event.event', 'event:9', '01JTESTBRAND000000000000A1', '01JTESTENTITY0000000000002');

    expect($refs->find('eventula', 'event.event', 'event:9', '01JTESTBRAND000000000000B1'))->toBeNull()
        ->and($refs->find('other', 'event.event', 'event:9', '01JTESTBRAND000000000000A1'))->toBeNull()
        ->and($refs->find('eventula', 'event.event', 'event:9', '01JTESTBRAND000000000000A1'))->toBe('01JTESTENTITY0000000000002');
});

it('refuses to point a reference at a second entity', function (): void {
    $refs = app(ExternalReferences::class);
    $refs->record('eventula', 'commerce.order', 'purchase:560', '01JTESTBRAND000000000000A1', '01JTESTENTITY0000000000003');

    $refs->record('eventula', 'commerce.order', 'purchase:560', '01JTESTBRAND000000000000A1', '01JTESTENTITY0000000000004');
})->throws(ExternalReferenceConflict::class);

it('records nothing when creation throws', function (): void {
    $refs = app(ExternalReferences::class);

    try {
        DB::transaction(fn () => $refs->claim('eventula', 'identity.account', 'user:1', null, fn () => throw new RuntimeException('no')));
    } catch (RuntimeException) {
    }

    expect($refs->find('eventula', 'identity.account', 'user:1', null))->toBeNull()
        ->and(ExternalReference::query()->where('reference', 'user:1')->exists())->toBeFalse();
});

it('keeps operator-wide references unique despite the NULL brand', function (): void {
    $refs = app(ExternalReferences::class);
    $refs->record('eventula', 'identity.account', 'user:5', null, '01JTESTENTITY0000000000005');

    expect(fn () => ExternalReference::query()->create([
        'brand_id' => null, 'source' => 'eventula', 'entity_type' => 'identity.account',
        'reference' => 'user:5', 'entity_id' => '01JTESTENTITY0000000000006',
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('takes the advisory lock before it reads', function (): void {
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    app(ExternalReferences::class)->claim('eventula', 'event.venue', 'venue:1', null, fn () => '01JTESTENTITY0000000000007');

    $lock = collect($statements)->search(fn ($sql) => str_contains($sql, 'pg_advisory_xact_lock'));
    $select = collect($statements)->search(fn ($sql) => str_contains($sql, 'from "external_references"'));

    expect($lock)->not->toBeFalse()->and($lock)->toBeLessThan($select);
});

it('answers created=false when the same entity is recorded twice', function (): void {
    $refs = app(ExternalReferences::class);

    $first = $refs->record('eventula', 'event.venue', 'venue:2', null, '01JTESTENTITY0000000000008');
    $second = $refs->record('eventula', 'event.venue', 'venue:2', null, '01JTESTENTITY0000000000008');

    expect($first->created)->toBeTrue()->and($second->created)->toBeFalse();
});

it('reuses the existing row for a brand-scoped claim', function (): void {
    $refs = app(ExternalReferences::class);
    $brand = '01JTESTBRAND000000000000A1';

    $refs->claim('eventula', 'event.event', 'event:1', $brand, fn () => '01JTESTENTITY0000000000009');
    $again = $refs->claim('eventula', 'event.event', 'event:1', $brand, fn () => '01JTESTENTITY0000000000010');

    expect($again->created)->toBeFalse()->and($again->id)->toBe('01JTESTENTITY0000000000009')
        ->and(ExternalReference::query()->where('reference', 'event:1')->count())->toBe(1);
});

it('leaves no reference when creation throws without an outer transaction', function (): void {
    expect(fn () => app(ExternalReferences::class)->claim('eventula', 'identity.account', 'user:2', null, fn () => throw new RuntimeException('no')))
        ->toThrow(RuntimeException::class);

    expect(ExternalReference::query()->where('reference', 'user:2')->exists())->toBeFalse();
});
