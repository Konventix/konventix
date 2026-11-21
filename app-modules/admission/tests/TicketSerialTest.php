<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Actions\IssueAdmissionsForRegistration;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Documents\TicketDocumentRenderer;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Support\TicketSerial;
use Konventix\Identity\Models\User;
use Konventix\Platform\Locales\Locales;

/**
 * The collector number (#824): a running number per event, drawn from a
 * locked counter inside the issuing transaction, never reused, worded
 * "SX32 · Nr. 0042" everywhere it is shown.
 *
 * Helpers prefixed `serial*`, process-global (.ai/rules/tests.md).
 */
function serialIssue(string $brandId, string $eventId, int $quantity = 1): array
{
    return app(IssueAdmissionsForRegistration::class)->handle(
        (string) Str::ulid(),
        $eventId,
        $brandId,
        (string) Str::ulid(),
        [['kind' => 'admission', 'role' => 'visitor', 'quantity' => $quantity, 'resource_type_id' => null]],
    );
}

it('numbers the tickets of an event 1, 2, 3 in issue order, crew tickets among them', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    $first = serialIssue($brand->id, $eventId, 2);
    $crew = app(IssueCrewAdmission::class)->handle($eventId, $brand->id, (string) Str::ulid());
    $later = serialIssue($brand->id, $eventId);

    expect(collect($first)->pluck('serial')->all())->toBe([1, 2])
        ->and($crew->serial)->toBe(3)
        ->and($later[0]->serial)->toBe(4)
        ->and(DB::table('admission_event_serials')->where('event_id', $eventId)->value('last_serial'))->toBe(4);
});

it('counts every event on its own', function (): void {
    $brand = $this->withBrand();
    $a = (string) Str::ulid();
    $b = (string) Str::ulid();

    serialIssue($brand->id, $a, 3);
    $other = serialIssue($brand->id, $b);

    expect($other[0]->serial)->toBe(1)
        ->and(serialIssue($brand->id, $a)[0]->serial)->toBe(4);
});

it('keeps the number of a revoked ticket and never hands it out again', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    $issued = serialIssue($brand->id, $eventId, 2);
    $issued[1]->forceFill(['state' => AdmissionState::Revoked])->save();

    expect($issued[1]->fresh()->serial)->toBe(2)
        ->and(serialIssue($brand->id, $eventId)[0]->serial)->toBe(3);
});

it('gives a rolled-back issue its number back, with no gap', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    serialIssue($brand->id, $eventId);

    try {
        DB::transaction(function () use ($brand, $eventId): void {
            serialIssue($brand->id, $eventId);

            throw new RuntimeException('the purchase fell over');
        });
    } catch (RuntimeException) {
        // expected
    }

    expect(serialIssue($brand->id, $eventId)[0]->serial)->toBe(2);
});

it('refuses two tickets of one event with the same number', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    Admission::factory()->create(['event_id' => $eventId, 'serial' => 7]);

    expect(fn () => DB::transaction(fn () => Admission::factory()->create(['event_id' => $eventId, 'serial' => 7])))
        ->toThrow(QueryException::class);

    // Tickets without a number (issued before the column) may coexist.
    Admission::factory()->count(2)->create(['event_id' => $eventId]);

    expect(Admission::query()->where('event_id', $eventId)->whereNull('serial')->count())->toBe(2);
});

it('words the number with the event name in capitals and four digits', function (): void {
    expect(TicketSerial::label(42, 'sx32'))->toBe('SX32 · No. 0042')
        ->and(TicketSerial::label(1, 'kon-fest-2026'))->toBe('KON-FEST-2026 · No. 0001')
        ->and(TicketSerial::label(12345, 'sx32'))->toBe('SX32 · No. 12345')
        ->and(TicketSerial::label(5, null))->toBe('No. 0005')
        ->and(TicketSerial::label(null, 'sx32'))->toBeNull();

    app(Locales::class)->within('de', function (): void {
        expect(TicketSerial::label(42, 'sx32'))->toBe('SX32 · Nr. 0042');
    });
});

it('backfills existing tickets per event in issue order and seeds the counters', function (): void {
    $brand = $this->withBrand();
    $a = (string) Str::ulid();
    $b = (string) Str::ulid();
    $migration = require __DIR__.'/../database/migrations/2026_11_21_100000_add_serial_to_admissions_table.php';

    $migration->down();

    // Issue order is created_at, then id: `c` is oldest, `a` and `b` tie.
    $rows = [
        [$a, '2026-10-01 10:00:00', '01k0000000000000000000000b'],
        [$a, '2026-10-01 09:00:00', '01k0000000000000000000000c'],
        [$b, '2026-10-02 10:00:00', '01k0000000000000000000000d'],
        [$a, '2026-10-01 10:00:00', '01k0000000000000000000000a'],
    ];

    foreach ($rows as [$eventId, $createdAt, $id]) {
        DB::table('admissions')->insert([
            'id' => $id, 'brand_id' => $brand->id, 'registration_id' => (string) Str::ulid(), 'event_id' => $eventId,
            'role' => 'visitor', 'state' => 'issued', 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
    }

    $migration->up();

    $serials = DB::table('admissions')->pluck('serial', 'id')->all();

    expect($serials['01k0000000000000000000000c'])->toBe(1)
        ->and(DB::table('admissions')->where('event_id', $a)->orderBy('serial')->pluck('id')->all())->toBe([
            '01k0000000000000000000000c', '01k0000000000000000000000a', '01k0000000000000000000000b',
        ])
        ->and(DB::table('admissions')->where('event_id', $b)->value('serial'))->toBe(1)
        ->and(DB::table('admission_event_serials')->where('event_id', $a)->value('last_serial'))->toBe(3)
        ->and(DB::table('admission_event_serials')->where('event_id', $b)->value('last_serial'))->toBe(1)
        // The next purchase carries on after the backfill.
        ->and(serialIssue($brand->id, $a)[0]->serial)->toBe(4);
});

it('shows the number on the ticket page and in the "My tickets" list', function (): void {
    $brand = $this->withBrand();
    ticketSigningKey($brand);
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId, ['slug' => 'sx32']);
    $holder = User::factory()->create();
    serialIssue($brand->id, $eventId, 41);
    $admission = Admission::factory()->create([
        'event_id' => $eventId,
        'holder_user_id' => $holder->id,
        'state' => AdmissionState::Assigned,
        'serial' => 42,
    ]);

    $this->actingAs($holder)
        ->get('/my/tickets/'.$admission->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('serial', 42)
            ->where('serialLabel', 'SX32 · No. 0042'));

    $this->actingAs($holder)
        ->get('/my/tickets')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('tickets.0.serialLabel', 'SX32 · No. 0042'));
});

it('prints a ticket that has a number on the PDF', function (): void {
    $brand = $this->withBrand(ticketOperatorBrand());
    ticketSigningKey($brand);
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId, ['slug' => 'sx32']);
    $numbered = ticketAdmissionFor($eventId, ticketPerson(), ['serial' => 42]);
    $plain = ticketAdmissionFor($eventId, ticketPerson());

    $bytes = app(TicketDocumentRenderer::class)->render(collect([$numbered, $plain]));

    expect(str_starts_with($bytes, '%PDF'))->toBeTrue();
});
