<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Actions\CheckInFromConsole;
use Konventix\Admission\Actions\ExportAttendees;
use Konventix\Admission\Actions\IssueBadge;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeIssuance;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Queries\AttendeeEventQuery;
use Konventix\Admission\Queries\AttendeeListQuery;
use Konventix\Admission\Queries\AttendeeTicketQuery;
use Konventix\Admission\Queries\BadgeAdmissionQuery;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * ADR-0015 for the attendee console (addendum §3.2, §3.3, R3, R9): one denial
 * and one allow per Action, the four Queries' capabilities and their console
 * scope, the badge's 403-before-404 and the list's badge flag. The pages
 * themselves stay pinned by AttendeeListTest, AttendeeExportTest,
 * TicketDetailPageTest, ConsoleCheckInRoutesTest, EntranceCheckInTabTest and
 * BadgeDocumentTest.
 */
it('refuses CheckInFromConsole without check-in-attendees, audited, writing nothing', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $ticket = attendeeTicket($brand, $event['eventId']);

    admissionAssertDenied(CheckInFromConsole::class, $ticket, $event['eventId'], (string) Str::ulid(), 'in', []);

    expect(CheckIn::withoutBrandScope()->count())->toBe(0);
});

it('refuses IssueBadge without print-badge, audited, printing nothing', function (): void {
    $this->withBrand();
    $ticket = Admission::factory()->create();

    admissionAssertDenied(IssueBadge::class, $ticket);

    expect(BadgeIssuance::withoutBrandScope()->count())->toBe(0);
});

it('refuses ExportAttendees without check-in-attendees, audited, recording no export', function (): void {
    $brand = $this->withBrand();
    $summary = ticketEventSummary($brand, (string) Str::ulid());

    admissionAssertDenied(ExportAttendees::class, $summary, ['search' => null, 'rows' => 0]);

    expect(AuditLogEntry::query()->where('action', 'admission.attendees.exported')->exists())->toBeFalse();
});

it('lets an attendee-desk console user check a ticket in and record an export through the dispatcher', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
    $brand = $this->withBrand();
    // `attendeeFixture()` gives the event its entrance day 2026-10-16, so the
    // check-in is accepted rather than refused as `outside_event_day`.
    $eventId = attendeeFixture($brand)['eventId'];
    $summary = EventSummary::withoutBrandScope()->where('event_id', $eventId)->sole();
    $ticket = attendeeTicket($brand, $eventId, ticketPerson());
    [$operator, $desk] = attendeeConsoleOperator($brand);
    admissionConsoleSignIn($operator, $desk);
    $dispatcher = app(ActionDispatcher::class);

    $row = $dispatcher->dispatch(CheckInFromConsole::class, $ticket, $eventId, (string) $desk->getKey(), 'in', []);
    $dispatcher->dispatch(ExportAttendees::class, $summary, ['search' => 'Erika', 'sort' => 'name', 'dir' => 'asc', 'rows' => 1]);

    $export = AuditLogEntry::query()->where('action', 'admission.attendees.exported')->sole();

    // Derivation: the audit's actor is the dispatcher's (the console user),
    // its subject and brand the event's, its context what was passed.
    expect($row->admission_id)->toBe($ticket->id)
        ->and($row->result)->toBe(CheckInResult::Accepted)
        ->and($export->subject_id)->toBe($eventId)
        ->and($export->brand_id)->toBe($brand->id)
        ->and($export->actor_user_id)->toBe((string) $desk->getKey())
        ->and($export->context['search'])->toBe('Erika')
        ->and($export->context['rows'])->toBe(1);
});

it('lets a print-badge console user print a badge through the dispatcher', function (): void {
    $brand = $this->withBrand();
    $ticket = Admission::factory()->create();
    [$operator, $printer] = attendeeConsoleOperator($brand, ['platform.access-admin', 'admission.print-badge']);
    admissionConsoleSignIn($operator, $printer);

    $bytes = app(ActionDispatcher::class)->dispatch(IssueBadge::class, $ticket, (string) $printer->getKey(), 'Erika Musterfrau');

    expect(str_starts_with((string) $bytes, '%PDF'))->toBeTrue()
        ->and(BadgeIssuance::withoutBrandScope()->where('admission_id', $ticket->id)->value('issued_by_user_id'))->toBe((string) $printer->getKey());
});

it('refuses the attendee Queries without check-in-attendees and the badge Query without print-badge, logged', function (string $query): void {
    Log::spy();
    $brand = $this->withBrand();
    [$operator, $nobody] = attendeeConsoleOperator($brand, ['platform.access-admin']);
    admissionConsoleSignIn($operator, $nobody);

    expect(fn () => app(ActionDispatcher::class)->query($query))->toThrow(AuthorizationDenied::class);
    assertAuthorizationDeniedLogged($query);
})->with([AttendeeEventQuery::class, AttendeeListQuery::class, AttendeeTicketQuery::class, BadgeAdmissionQuery::class]);

it('narrows the attendee and ticket Queries to the console scope', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);
    $ticket = attendeeTicket($brand, $eventId);
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'attendee-console-foreign']);
    $this->withBrand($foreign);
    $foreignEventId = (string) Str::ulid();
    $foreignSummary = ticketEventSummary($foreign, $foreignEventId);
    Admission::factory()->create(['event_id' => $foreignEventId]);
    $this->withBrand($brand);
    [$operator, $desk] = attendeeConsoleOperator($brand, ['platform.access-admin', 'admission.check-in-attendees', 'admission.print-badge']);
    admissionConsoleSignIn($operator, $desk);
    $dispatcher = app(ActionDispatcher::class);
    $sort = ['column' => AttendeeListQuery::SORT_NAME, 'direction' => 'asc'];

    // Derivation: the foreign brand belongs to another operator, so it is not
    // in this operator user's scope: its event, its ticket and its list read
    // nothing, while the own ones read exactly the one row.
    expect($dispatcher->query(AttendeeEventQuery::class, [$brand->id, $foreign->id])->pluck('event_id')->all())->toBe([$eventId])
        ->and($dispatcher->query(AttendeeTicketQuery::class, [$brand->id, $foreign->id])->pluck('id')->all())->toBe([$ticket->id])
        ->and($dispatcher->query(BadgeAdmissionQuery::class, [$foreign->id])->count())->toBe(0)
        ->and($dispatcher->query(AttendeeListQuery::class, $summary, null, [], $sort, LatestAcceptedCheckIn::day($brand->id, $eventId, now()))->get()->pluck('id')->all())->toBe([$ticket->id])
        ->and($dispatcher->query(AttendeeListQuery::class, $foreignSummary, null, [], $sort, LatestAcceptedCheckIn::day($foreign->id, $foreignEventId, now()))->get()->all())->toBe([]);
});

// Addendum §3.3: the badge's capability 403 still comes before the row 404.
it('answers 403 to an account without print-badge before it looks at whose badge it asks for', function (): void {
    $brand = $this->withBrand();
    $ticket = Admission::factory()->create();
    [, $nobody] = attendeeConsoleOperator($brand, ['platform.access-admin'], Operator::factory()->create(), 'admin.badge-order.test');

    $this->actingAs($nobody)
        ->get('http://admin.badge-order.test/admin/admissions/'.$ticket->id.'/badge')
        ->assertForbidden();

    expect(BadgeIssuance::withoutBrandScope()->count())->toBe(0);
});

// R3: the list has no single admission, so its flag is the Action's capability.
it('offers badge printing on the attendee list to a holder of print-badge', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    [$operator, $admin] = attendeeConsoleOperator($brand, ['platform.access-admin', 'admission.check-in-attendees', 'admission.print-badge']);

    $this->actingAs($admin)
        ->get(attendeeListUrl($operator, $event['eventId']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canPrintBadge', true));
});
