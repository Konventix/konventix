<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Queries\AdmissionStatsEventQuery;
use Konventix\Admission\Queries\CheckInLogEventQuery;
use Konventix\Admission\Queries\CheckInLogQuery;
use Konventix\Admission\Queries\EntranceSetupEventQuery;
use Konventix\Admission\Queries\EventAdmissionStatsQuery;
use Konventix\Admission\Stats\EventAdmissionStats;
use Konventix\Admission\Support\EntranceTabs;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * ADR-0015 for the check-in log, the admission stats and the Einlass tabs
 * (addendum §3.3, umbrella §4.3): the four Queries' capabilities and their
 * narrowing, the stats reader the dashboard shares (addendum §4), and the
 * tabs offered per Query capability. The pages stay pinned by CheckInLogTest,
 * AdmissionStatsTest and EntranceConsoleAccessTest.
 */
it('refuses the log and stats Queries without their capability, logged', function (string $query): void {
    Log::spy();
    $brand = $this->withBrand();
    [$operator, $nobody] = entranceConsole($brand, ['platform.access-admin']);
    admissionConsoleSignIn($operator, $nobody);

    expect(fn () => app(ActionDispatcher::class)->query($query))->toThrow(AuthorizationDenied::class);
    assertAuthorizationDeniedLogged($query);
})->with([CheckInLogEventQuery::class, CheckInLogQuery::class, AdmissionStatsEventQuery::class, EventAdmissionStatsQuery::class]);

it('narrows the check-in log to its event and to the console scope', function (): void {
    $brand = $this->withBrand();
    $lane = entranceTestLane();
    $summary = ticketEventSummary($brand, $lane['eventId']);
    $checkIn = cancelTestCheckIn($lane, Admission::factory()->create(['event_id' => $lane['eventId']]), '2026-10-16T18:00:00Z');
    $other = entranceTestLane();
    cancelTestCheckIn($other, Admission::factory()->create(['event_id' => $other['eventId']]), '2026-10-16T18:05:00Z');
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'entrance-log-foreign']);
    $foreignSummary = ticketEventSummary($foreign, (string) Str::ulid());
    [$operator, $staff] = entranceConsole($brand, ['platform.access-admin', 'admission.view-check-in-log']);
    admissionConsoleSignIn($operator, $staff);
    $dispatcher = app(ActionDispatcher::class);
    $filters = ['result' => null, 'checkpoint' => null];

    // Derivation: two check-ins exist, one at a door of this event; the
    // foreign brand is another operator's and outside the scope.
    expect($dispatcher->query(CheckInLogEventQuery::class, [$brand->id, $foreign->id])->pluck('event_id')->all())->toBe([$lane['eventId']])
        ->and($dispatcher->query(CheckInLogQuery::class, $summary, $filters, null, null)->get()->pluck('id')->all())->toBe([$checkIn->id])
        ->and($dispatcher->query(CheckInLogQuery::class, $foreignSummary, $filters, null, null)->get()->all())->toBe([]);
});

it('reads an event\'s admissions only with a summary and only within the console scope', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);
    Admission::factory()->count(2)->create(['event_id' => $eventId]);
    $bare = (string) Str::ulid();
    Admission::factory()->create(['event_id' => $bare]);
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'admission-stats-foreign']);
    $this->withBrand($foreign);
    $foreignEventId = (string) Str::ulid();
    ticketEventSummary($foreign, $foreignEventId);
    Admission::factory()->create(['event_id' => $foreignEventId]);
    $this->withBrand($brand);
    [$operator, $staff] = entranceConsole($brand, ['platform.access-admin', 'admission.view-admissions']);
    admissionConsoleSignIn($operator, $staff);
    $dispatcher = app(ActionDispatcher::class);

    // Derivation: two admissions of the own event; none for an event without
    // a summary or of a brand outside the scope; a system actor (a dashboard
    // job) reads the foreign event's one admission.
    expect($dispatcher->query(EventAdmissionStatsQuery::class, $eventId)->count())->toBe(2)
        ->and($dispatcher->query(EventAdmissionStatsQuery::class, $bare)->count())->toBe(0)
        ->and($dispatcher->query(EventAdmissionStatsQuery::class, $foreignEventId)->count())->toBe(0)
        ->and($dispatcher->as(Actor::system('admission:test'))->query(EventAdmissionStatsQuery::class, $foreignEventId)->count())->toBe(1)
        ->and($dispatcher->query(AdmissionStatsEventQuery::class, [$brand->id, $foreign->id])->pluck('event_id')->all())->toBe([$eventId]);
});

it('computes the stats figures from the Query\'s builder, on the given day or every day', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);

    $inTwice = Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Assigned]);
    $inAndOut = Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Assigned]);
    Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Issued]);
    Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Issued]);
    $rejected = Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Issued]);
    $crew = Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Assigned, 'assignment_id' => (string) Str::ulid()]);
    $revoked = Admission::factory()->create(['event_id' => $eventId, 'state' => AdmissionState::Revoked]);

    CheckIn::factory()->count(2)->create(['admission_id' => $inTwice->id]);
    CheckIn::factory()->create(['admission_id' => $inAndOut->id]);
    CheckIn::factory()->create(['admission_id' => $inAndOut->id, 'direction' => 'out']);
    CheckIn::factory()->rejected('already_in')->create(['admission_id' => $rejected->id]);
    CheckIn::factory()->create(['admission_id' => $crew->id]);
    CheckIn::factory()->create(['admission_id' => $revoked->id]);

    $admissions = app(ActionDispatcher::class)->as(Actor::system('admission:test'))->query(EventAdmissionStatsQuery::class, $eventId);
    $stats = app(EventAdmissionStats::class);
    $everyDay = $stats->guestCheckIns($admissions, $brand->id, null);
    $onADay = $stats->guestCheckIns($admissions, $brand->id, (string) Str::ulid());

    // Derivation (AdmissionStatsTest's scenario): states 3 issued, 3 assigned
    // (crew included), 1 revoked; guests = 7 minus crew minus revoked = 5;
    // checked in = the two with a standing accepted `in`. No check-in carries
    // the random day id, so on that day nobody is checked in.
    expect($stats->stateCounts($admissions))->toEqual(['issued' => 3, 'assigned' => 3, 'revoked' => 1, 'expired' => 0])
        ->and($everyDay->checkedIn)->toBe(2)
        ->and($everyDay->issuedGuests)->toBe(5)
        ->and($onADay->checkedIn)->toBe(0)
        ->and($onADay->issuedGuests)->toBe(5);
});

it('offers the Einlass tabs whose page Query the person may run, in display order', function (): void {
    $brand = $this->withBrand();
    [$operator, $logOnly] = entranceConsole($brand, ['platform.access-admin', 'admission.view-check-in-log']);
    [, $desk] = entranceConsole($brand, ['platform.access-admin', 'admission.check-in-attendees', 'admission.manage-checkpoints', 'admission.view-check-in-log']);

    admissionConsoleSignIn($operator, $logOnly);
    $logTabs = EntranceTabs::visible();
    admissionConsoleSignIn($operator, $desk);

    expect($logTabs)->toBe(['log'])
        ->and(EntranceTabs::visible())->toBe(['check-in', 'devices', 'label-stations', 'checkpoints', 'door-checks', 'log'])
        ->and(EntranceTabs::eventQueryOf('log'))->toBe(CheckInLogEventQuery::class)
        ->and(EntranceTabs::eventQueryOf('devices'))->toBe(EntranceSetupEventQuery::class);
});

it('offers no Einlass tab without a signed-in person', function (): void {
    expect(EntranceTabs::visible())->toBe([]);
});
