<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Queries\EventAdmissionStatsQuery;
use Konventix\Admission\Tests\Fixtures\FixedEventTimeline;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Admission's "Heute eingecheckt" card (#515, step-2 addendum §4): per
 * selected brand whose next event is running, guests checked in today
 * against guest tickets — the event desk's own two figures. The clock stands
 * at 2026-10-17 12:00 UTC; Brand A's event runs from 16 to 18 October,
 * Brand B's starts on 7 November.
 */
function checkedInCardUrl(): string
{
    return 'http://admin.dash-checkin.test/admin/dashboard/admission/checked-in';
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
    $this->a = Brand::factory()->create(['slug' => 'checkin-a', 'name' => 'Brand A']);
    $this->b = Brand::factory()->create(['slug' => 'checkin-b', 'name' => 'Brand B']);
    $this->runningA = FixedEventTimeline::event($this->a, 'Kon A 2026', '2026-10-16 08:00:00', '2026-10-18 16:00:00', running: true);
    $this->upcomingB = FixedEventTimeline::event($this->b, 'Kon B 2026', '2026-11-07 08:00:00', '2026-11-08 16:00:00');
    // `EventAdmissionStatsQuery` takes the event's brand from Admission's own
    // event summary (Task 8c): without one it reads no rows.
    ticketEventSummary($this->a, $this->runningA->id, ['name' => 'Kon A 2026', 'slug' => 'kon-a-2026']);
    ticketEventSummary($this->b, $this->upcomingB->id, ['name' => 'Kon B 2026', 'slug' => 'kon-b-2026']);
    app()->instance(EventTimeline::class, new FixedEventTimeline(next: [
        $this->a->getKey() => $this->runningA,
        $this->b->getKey() => $this->upcomingB,
    ]));
});

it('offers the card as live and answers its figures only to a reader of admissions', function (): void {
    Log::spy();
    [, $reader] = dashboardConsoleOperator(['admission.view-admissions'], 'admin.dash-checkin.test');
    [, $other] = dashboardConsoleOperator(['admission.check-in-attendees'], 'admin.dash-checkin.test');

    $this->actingAs($reader)->get('http://admin.dash-checkin.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => collect($cards)->contains(
            fn (array $card): bool => $card['key'] === 'admission.checked-in'
                && $card['zone'] === 'next-event'
                && $card['live'] === true
                && $card['component'] === 'admission/dashboard/CheckedInCard'
                && $card['url'] === '/admin/dashboard/admission/checked-in',
        )));
    app()->forgetScopedInstances();

    // The desk's check-in capability alone (the Entrance Desk role) is not enough.
    $this->actingAs($other)->get('http://admin.dash-checkin.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => ! collect($cards)->contains('key', 'admission.checked-in')));
    app()->forgetScopedInstances();

    dashboardCardResponse($reader, checkedInCardUrl())->assertOk();
    dashboardCardResponse($other, checkedInCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(EventAdmissionStatsQuery::class);
});

it('counts guests checked in today against guest tickets, as the event desk does', function (): void {
    [, $reader] = dashboardConsoleOperator(['admission.view-admissions'], 'admin.dash-checkin.test');
    $this->withBrand($this->a);
    $eventId = $this->runningA->id;
    $dayOne = (string) Str::ulid();
    $dayTwo = (string) Str::ulid();
    EntranceEventProfile::factory()->withDays([
        ['day_id' => $dayOne, 'date' => '2026-10-16', 'sequence' => 1, 'label' => 'Day 1'],
        ['day_id' => $dayTwo, 'date' => '2026-10-17', 'sequence' => 2, 'label' => 'Day 2'],
    ])->create(['event_id' => $eventId]);

    $yesterdayOnly = Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Assigned]);
    $inAndOut = Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Assigned]);
    $twice = Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Assigned]);
    Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Issued]);
    $refused = Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Issued]);
    // Not guests' tickets: a crew admission (assignment_id), a revoked one.
    $crew = Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Assigned, 'assignment_id' => (string) Str::ulid()]);
    $revoked = Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Revoked]);

    CheckIn::factory()->onDay($dayOne)->create(['admission_id' => $yesterdayOnly->id]);
    CheckIn::factory()->onDay($dayTwo)->create(['admission_id' => $inAndOut->id]);
    CheckIn::factory()->onDay($dayTwo)->create(['admission_id' => $inAndOut->id, 'direction' => 'out']);
    CheckIn::factory()->onDay($dayTwo)->count(2)->create(['admission_id' => $twice->id]);
    CheckIn::factory()->onDay($dayTwo)->rejected('already_in')->create(['admission_id' => $refused->id]);
    CheckIn::factory()->onDay($dayTwo)->create(['admission_id' => $crew->id]);
    CheckIn::factory()->onDay($dayTwo)->create(['admission_id' => $revoked->id]);

    $json = dashboardCardResponse($reader, checkedInCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();

    // Checked in today: in-and-out (still counts — not "inside now") and twice;
    // yesterday's guest is not in today. Guest tickets: five (crew, revoked out).
    expect($json['events'])->toBe([[
        'brandId' => $this->a->getKey(),
        'brandName' => 'Brand A',
        'eventId' => $eventId,
        'eventName' => 'Kon A 2026',
        'checkedIn' => 2,
        'guestTickets' => 5,
    ]]);
});

it('shows only brands whose next event is running when all brands are selected', function (): void {
    [, $reader] = dashboardConsoleOperator(['admission.view-admissions'], 'admin.dash-checkin.test');
    Brand::factory()->create(['slug' => 'checkin-c', 'name' => 'Brand C']);
    $this->withBrand($this->a);
    $guest = Admission::factory()->create(['event_id' => $this->runningA->id, 'state' => AdmissionState::Assigned]);
    CheckIn::factory()->create(['admission_id' => $guest->id]);
    $this->withBrand($this->b);
    Admission::factory()->create(['event_id' => $this->upcomingB->id, 'state' => AdmissionState::Assigned]);

    $events = dashboardCardResponse($reader, checkedInCardUrl())->assertOk()->json('events');

    expect(collect($events)->pluck('brandId')->all())->toBe([$this->a->getKey()])
        ->and($events[0]['checkedIn'])->toBe(1)
        ->and($events[0]['guestTickets'])->toBe(1);
});

it('keeps a brand user to the brand they work in', function (): void {
    dashboardConsoleOperator([], 'admin.dash-checkin.test');
    $userB = brandConsoleUser($this->b, ['platform.access-admin', 'admission.view-admissions']);
    $userA = brandConsoleUser($this->a, ['platform.access-admin', 'admission.view-admissions']);
    $this->withBrand($this->a);
    $guest = Admission::factory()->create(['event_id' => $this->runningA->id, 'state' => AdmissionState::Assigned]);
    CheckIn::factory()->create(['admission_id' => $guest->id]);

    expect(dashboardCardResponse($userB, checkedInCardUrl())->assertOk()->json('events'))->toBe([])
        ->and(collect(dashboardCardResponse($userA, checkedInCardUrl())->assertOk()->json('events'))->pluck('brandId')->all())->toBe([$this->a->getKey()]);
});

it('answers no rows when no selected brand has a running event', function (): void {
    app()->instance(EventTimeline::class, new FixedEventTimeline(next: [$this->b->getKey() => $this->upcomingB]));
    [, $reader] = dashboardConsoleOperator(['admission.view-admissions'], 'admin.dash-checkin.test');

    expect(dashboardCardResponse($reader, checkedInCardUrl())->assertOk()->json('events'))->toBe([]);
});

it('reads live, without the trends cache', function (): void {
    [, $reader] = dashboardConsoleOperator(['admission.view-admissions'], 'admin.dash-checkin.test');
    $pick = [ConsoleSelection::SESSION_BRAND => $this->a->getKey()];
    $this->withBrand($this->a);
    $first = Admission::factory()->create(['event_id' => $this->runningA->id, 'state' => AdmissionState::Assigned]);
    $second = Admission::factory()->create(['event_id' => $this->runningA->id, 'state' => AdmissionState::Assigned]);
    CheckIn::factory()->create(['admission_id' => $first->id]);

    expect(dashboardCardResponse($reader, checkedInCardUrl(), $pick)->json('events.0.checkedIn'))->toBe(1);

    $this->withBrand($this->a);
    CheckIn::factory()->create(['admission_id' => $second->id]);

    expect(dashboardCardResponse($reader, checkedInCardUrl(), $pick)->json('events.0.checkedIn'))->toBe(2);
});

it('checks the capability first even when no brand has a next event', function (): void {
    Log::spy();
    app()->instance(EventTimeline::class, new FixedEventTimeline);
    [, $other] = dashboardConsoleOperator(['admission.check-in-attendees'], 'admin.dash-checkin.test');

    dashboardCardResponse($other, checkedInCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(EventAdmissionStatsQuery::class);
});
