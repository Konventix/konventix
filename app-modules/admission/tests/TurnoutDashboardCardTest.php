<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Queries\TurnoutQuery;
use Konventix\Admission\Tests\Fixtures\FixedEventTimeline;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Dashboard\TimelineEvent;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Admission's "Anwesenheit je Veranstaltung" card (#515, step-2 addendum
 * §4): per event that ended in the period (EventTimeline, fixed here),
 * guests with any standing check-in against guest tickets, cached five
 * minutes. The clock stands at 2026-10-17 12:00 UTC; Brand A counts in
 * Berlin, where the 30-day period starts at 00:00 on 18 September
 * (22:00 UTC on 17 September).
 */
function turnoutCardUrl(): string
{
    return 'http://admin.dash-turnout.test/admin/dashboard/admission/turnout';
}

/** A guest ticket of `$eventId` with `$ins` accepted `in` scans; the caller has set the brand context. */
function turnoutCardTicket(string $eventId, int $ins, array $overrides = []): Admission
{
    $admission = Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Assigned, ...$overrides]);

    if ($ins > 0) {
        CheckIn::factory()->count($ins)->create(['admission_id' => $admission->id]);
    }

    return $admission;
}

/**
 * The scene every turnout test reads. Brand A: Early Kon (ends 23:30 on
 * 17 September in Berlin, before the period) and Late Kon (ends 00:30 on
 * 18 September in Berlin, in it), one ticket each, both in; Empty Kon
 * without tickets; Summer Kon with three guest tickets — one in on two days,
 * one in and out, one only refused — beside a crew and a revoked ticket that
 * were both scanned. Brand B: B Kon, two tickets, one in.
 *
 * @param  array<string, TimelineEvent>  $events
 * @return array{refused: Admission}
 */
function turnoutCardScene(Brand $a, Brand $b, array $events): array
{
    $context = app(BrandContext::class);

    $context->set($a);
    turnoutCardTicket($events['early']->id, ins: 1);
    turnoutCardTicket($events['late']->id, ins: 1);
    $twoDays = turnoutCardTicket($events['summer']->id, ins: 0);
    CheckIn::factory()->onDay((string) Str::ulid())->create(['admission_id' => $twoDays->id]);
    CheckIn::factory()->onDay((string) Str::ulid())->create(['admission_id' => $twoDays->id]);
    $inAndOut = turnoutCardTicket($events['summer']->id, ins: 1);
    CheckIn::factory()->create(['admission_id' => $inAndOut->id, 'direction' => 'out']);
    $refused = turnoutCardTicket($events['summer']->id, ins: 0);
    CheckIn::factory()->rejected('already_in')->create(['admission_id' => $refused->id]);
    turnoutCardTicket($events['summer']->id, ins: 1, overrides: ['assignment_id' => (string) Str::ulid()]);
    turnoutCardTicket($events['summer']->id, ins: 1, overrides: ['state' => AdmissionState::Revoked]);

    $context->set($b);
    turnoutCardTicket($events['b']->id, ins: 1);
    turnoutCardTicket($events['b']->id, ins: 0);

    return ['refused' => $refused];
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
    $this->a = Brand::factory()->create(['slug' => 'turnout-a', 'name' => 'Brand A']);
    $this->b = Brand::factory()->create(['slug' => 'turnout-b', 'name' => 'Brand B']);
    BrandMailSettings::factory()->create(['brand_id' => $this->a->getKey(), 'timezone' => 'Europe/Berlin']);
    $this->events = [
        'early' => FixedEventTimeline::event($this->a, 'Early Kon', '2026-09-16 08:00:00', '2026-09-17 21:30:00'),
        'late' => FixedEventTimeline::event($this->a, 'Late Kon', '2026-09-16 08:00:00', '2026-09-17 22:30:00'),
        'b' => FixedEventTimeline::event($this->b, 'B Kon', '2026-10-02 08:00:00', '2026-10-03 16:00:00'),
        'empty' => FixedEventTimeline::event($this->a, 'Empty Kon', '2026-10-04 08:00:00', '2026-10-05 16:00:00'),
        'summer' => FixedEventTimeline::event($this->a, 'Summer Kon', '2026-10-09 08:00:00', '2026-10-10 16:00:00'),
    ];
    app()->instance(EventTimeline::class, new FixedEventTimeline(ended: array_values($this->events)));
});

it('offers the card and answers its figures only to a reader of admissions', function (): void {
    Log::spy();
    [, $reader] = dashboardConsoleOperator(['admission.view-admissions'], 'admin.dash-turnout.test');
    [, $other] = dashboardConsoleOperator(['admission.check-in-attendees'], 'admin.dash-turnout.test');

    $this->actingAs($reader)->get('http://admin.dash-turnout.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => collect($cards)->contains(
            fn (array $card): bool => $card['key'] === 'admission.turnout'
                && $card['zone'] === 'trends'
                && $card['live'] === false
                && $card['component'] === 'admission/dashboard/TurnoutCard'
                && $card['url'] === '/admin/dashboard/admission/turnout',
        )));
    app()->forgetScopedInstances();

    $this->actingAs($other)->get('http://admin.dash-turnout.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => ! collect($cards)->contains('key', 'admission.turnout')));
    app()->forgetScopedInstances();

    dashboardCardResponse($reader, turnoutCardUrl())->assertOk();
    dashboardCardResponse($other, turnoutCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(TurnoutQuery::class);
});

it('counts each event that ended in the period in the picked brand\'s zone', function (): void {
    [, $reader] = dashboardConsoleOperator(['admission.view-admissions'], 'admin.dash-turnout.test');
    turnoutCardScene($this->a, $this->b, $this->events);

    $json = dashboardCardResponse($reader, turnoutCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();

    expect($json['events'])->toBe([
        [
            'brandId' => $this->a->getKey(),
            'brandName' => 'Brand A',
            'eventId' => $this->events['late']->id,
            'eventName' => 'Late Kon',
            'checkedIn' => 1,
            'guestTickets' => 1,
        ],
        [
            'brandId' => $this->a->getKey(),
            'brandName' => 'Brand A',
            'eventId' => $this->events['summer']->id,
            'eventName' => 'Summer Kon',
            'checkedIn' => 2,
            'guestTickets' => 3,
        ],
    ])
        ->and($json['checkedIn'])->toBe(3)
        ->and($json['guestTickets'])->toBe(4);
});

it('merges all brands by end, in UTC when their zones differ', function (): void {
    [, $reader] = dashboardConsoleOperator(['admission.view-admissions'], 'admin.dash-turnout.test');
    turnoutCardScene($this->a, $this->b, $this->events);

    $json = dashboardCardResponse($reader, turnoutCardUrl())->assertOk()->json();

    // In UTC the period starts at 00:00 on 18 September: Late Kon (22:30 UTC
    // on the 17th) is outside it now.
    expect(collect($json['events'])->pluck('eventName')->all())->toBe(['B Kon', 'Summer Kon'])
        ->and($json['events'][0]['brandName'])->toBe('Brand B')
        ->and($json['events'][0]['checkedIn'])->toBe(1)
        ->and($json['events'][0]['guestTickets'])->toBe(2)
        ->and($json['checkedIn'])->toBe(3)
        ->and($json['guestTickets'])->toBe(5);
});

it('keeps a brand user to the events of the brand they work in', function (): void {
    dashboardConsoleOperator([], 'admin.dash-turnout.test');
    $user = brandConsoleUser($this->b, ['platform.access-admin', 'admission.view-admissions']);
    turnoutCardScene($this->a, $this->b, $this->events);

    $json = dashboardCardResponse($user, turnoutCardUrl())->assertOk()->json();

    expect(collect($json['events'])->pluck('eventName')->all())->toBe(['B Kon'])
        ->and($json['guestTickets'])->toBe(2);
});

it('answers an empty period with no events and zero totals', function (): void {
    app()->instance(EventTimeline::class, new FixedEventTimeline);
    [, $reader] = dashboardConsoleOperator(['admission.view-admissions'], 'admin.dash-turnout.test');

    $json = dashboardCardResponse($reader, turnoutCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();

    expect($json)->toBe(['events' => [], 'checkedIn' => 0, 'guestTickets' => 0]);
});

it('caches the turnout for five minutes', function (): void {
    [, $reader] = dashboardConsoleOperator(['admission.view-admissions'], 'admin.dash-turnout.test');
    $pick = [ConsoleSelection::SESSION_BRAND => $this->a->getKey()];
    ['refused' => $refused] = turnoutCardScene($this->a, $this->b, $this->events);

    expect(dashboardCardResponse($reader, turnoutCardUrl(), $pick)->json('checkedIn'))->toBe(3);

    $this->withBrand($this->a);
    CheckIn::factory()->create(['admission_id' => $refused->id]);

    expect(dashboardCardResponse($reader, turnoutCardUrl(), $pick)->json('checkedIn'))->toBe(3);

    $this->travel(301)->seconds();

    expect(dashboardCardResponse($reader, turnoutCardUrl(), $pick)->json('checkedIn'))->toBe(4);
});

it('does not count an event that is still running as ended', function (): void {
    [, $reader] = dashboardConsoleOperator(['admission.view-admissions'], 'admin.dash-turnout.test');
    // Ends at 18:00 UTC today, six hours after the clock; the period's end is tomorrow's start.
    $tonight = FixedEventTimeline::event($this->a, 'Tonight Kon', '2026-10-16 08:00:00', '2026-10-17 18:00:00');
    app()->instance(EventTimeline::class, new FixedEventTimeline(ended: [...array_values($this->events), $tonight]));
    app(BrandContext::class)->set($this->a);
    turnoutCardTicket($tonight->id, ins: 1);

    $json = dashboardCardResponse($reader, turnoutCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();

    expect(collect($json['events'])->pluck('eventId')->all())->not->toContain($tonight->id);
});
