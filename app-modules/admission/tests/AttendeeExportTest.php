<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Admission\Support\TicketReference;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Platform\Models\Operator;

/**
 * The attendee CSV export (#103): streamed, the list's search, filters and
 * sort honoured, seat and check-in state as columns, a record in the audit
 * trail before the first byte, and the list's gate and operator scope.
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

/**
 * @return list<list<string>>
 */
function attendeeExportRows(string $csv): array
{
    expect(substr($csv, 0, 3))->toBe("\xEF\xBB\xBF");

    $rows = [];

    foreach (explode("\n", trim(substr($csv, 3))) as $line) {
        $rows[] = str_getcsv($line, ';', escape: '\\');
    }

    return $rows;
}

it('streams the filtered list with seat, ticket, check-in and reference columns', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $s = attendeeSeatScene($brand, $event['eventId']);
    [$operator, $admin] = attendeeConsoleOperator($brand);

    $response = $this->actingAs($admin)
        ->get(attendeeListUrl($operator, $event['eventId'], ['ticket_type' => 'Weekend Pass', 'sort' => 'seat'], '/export'))
        ->assertOk()
        ->assertDownload('attendees.csv');

    $csv = $response->streamedContent();
    $rows = attendeeExportRows($csv);

    expect(explode("\n", substr($csv, 3))[0])->toStartWith('Seat;Name;Username;')
        ->and($rows[0])->toBe(['Seat', 'Name', 'Username', 'Ticket type', 'Check-in', 'Last scan', 'Ticket', 'Registration'])
        // Derivation: two Weekend Pass tickets, natural seat order A-2 (Berta) before A-10 (Anna).
        ->and($rows)->toHaveCount(3)
        ->and($rows[1][0])->toBe('A-2')
        ->and($rows[1][1])->toBe('Berta')
        ->and($rows[1][3])->toBe('Weekend Pass')
        ->and($rows[1][4])->toBe('Not yet')
        ->and($rows[1][6])->toBe(TicketReference::of($s['b']->id))
        ->and($rows[1][7])->toBe(strtoupper(substr((string) $s['b']->registration_id, -8)))
        ->and($rows[2][0])->toBe('A-10');
});

it('takes every row, not one page', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    foreach (range(1, 230) as $n) {
        attendeeTicket($brand, $event['eventId'], holder: ticketPerson(['display_name' => sprintf('Gast %03d', $n)]));
    }
    [$operator, $admin] = attendeeConsoleOperator($brand);

    $rows = attendeeExportRows($this->actingAs($admin)
        ->get(attendeeListUrl($operator, $event['eventId'], [], '/export'))
        ->streamedContent());

    // Derivation: 230 tickets across two 200-row chunks, plus the header.
    expect($rows)->toHaveCount(231)
        ->and($rows[1][1])->toBe('Gast 001')
        ->and($rows[230][1])->toBe('Gast 230');
});

it('neutralises a cell a spreadsheet would run as a formula', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    attendeeTicket($brand, $event['eventId'], holder: ticketPerson(['display_name' => '=HYPERLINK("http://evil.test")', 'username' => '@sum']));
    [$operator, $admin] = attendeeConsoleOperator($brand);

    $rows = attendeeExportRows($this->actingAs($admin)
        ->get(attendeeListUrl($operator, $event['eventId'], [], '/export'))
        ->streamedContent());

    expect($rows[1][1])->toBe('\'=HYPERLINK("http://evil.test")')
        ->and($rows[1][2])->toBe('\'@sum');
});

it('records the export in the audit trail with its filters and row count', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    attendeeSeatScene($brand, $event['eventId']);
    [$operator, $admin] = attendeeConsoleOperator($brand);

    $this->actingAs($admin)
        ->get(attendeeListUrl($operator, $event['eventId'], ['ticket_type' => 'Day Ticket', 'search' => 'Dora'], '/export'))
        ->assertOk()
        ->streamedContent();

    $entry = AuditLogEntry::query()->where('action', 'admission.attendees.exported')->sole();

    expect($entry->subject_id)->toBe($event['eventId'])
        ->and($entry->brand_id)->toBe($brand->id)
        ->and($entry->actor_user_id)->toBe($admin->id)
        ->and($entry->context['ticket_type'])->toBe('Day Ticket')
        ->and($entry->context['search'])->toBe('Dora')
        ->and($entry->context['rows'])->toBe(1);
});

it('is 403 without the capability and records nothing', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    [$operator, $admin] = attendeeConsoleOperator($brand, ['platform.access-admin']);

    $this->actingAs($admin)->get(attendeeListUrl($operator, $event['eventId'], [], '/export'))->assertForbidden();

    expect(AuditLogEntry::query()->where('action', 'admission.attendees.exported')->exists())->toBeFalse();
});

it('is 404 for another operator\'s event and for an event without a summary, recording nothing', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    [$operator, $admin] = attendeeConsoleOperator($brand);
    $stranger = Operator::factory()->create();
    [$strangerOperator, $strangerAdmin] = attendeeConsoleOperator($brand, operator: $stranger, host: 'admin.elsewhere.test');

    $this->actingAs($strangerAdmin)
        ->get(attendeeListUrl($strangerOperator, $event['eventId'], [], '/export'))
        ->assertNotFound();

    app()->forgetScopedInstances();

    $this->actingAs($admin)
        ->get(attendeeListUrl($operator, (string) Str::ulid(), [], '/export'))
        ->assertNotFound();

    expect(AuditLogEntry::query()->where('action', 'admission.attendees.exported')->exists())->toBeFalse();
});
