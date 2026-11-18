<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Actions\RequestLabelBatch;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Labels\BadgeFieldsResolver;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeIssuance;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;
use Konventix\Admission\Models\Person;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;

/**
 * The label batch of the attendee list (#801): the crew's labels in one go,
 * through the reprint's own rules, one job per ticket in the list's order and
 * one audit entry for the batch.
 */

/**
 * An event with a station, three crew tickets named Zora, Anna and Mia (listed
 * by name: Anna, Mia, Zora) and a visitor, and a console account that may
 * print badges and check attendees in.
 *
 * @param  list<string>  $capabilities
 * @return array{eventId: string, station: LabelStation, crew: array<string, Admission>, visitor: Admission, operator: object, admin: object}
 */
function labelBatchScene(object $test, Brand $brand, array $capabilities = ['platform.access-admin', 'admission.print-badge', 'admission.check-in-attendees'], array $stationAttributes = []): array
{
    ['eventId' => $eventId] = attendeeFixture($brand);
    $station = LabelStation::factory()->create(array_merge(['event_id' => $eventId, 'last_seen_at' => now()], $stationAttributes));
    $crew = [];

    // Created out of name order, so the order of the jobs is the list's, not the insert's.
    foreach (['Zora', 'Anna', 'Mia'] as $name) {
        $crew[$name] = attendeeTicket($brand, $eventId, ticketPerson(['display_name' => $name]), overrides: ['registration_id' => null, 'role' => 'crew', 'state' => AdmissionState::Assigned]);
    }

    $visitor = attendeeTicket($brand, $eventId, ticketPerson(['display_name' => 'Bernd Besucher']));
    [$operator, $admin] = entranceConsole($brand, $capabilities);

    return compact('eventId', 'station', 'crew', 'visitor', 'operator', 'admin');
}

function labelBatchUrl(object $operator, string $eventId): string
{
    return attendeeListUrl($operator, $eventId, [], '/label-batch');
}

/** The jobs in the order the station fetches them: creation time, then id. */
function labelBatchJobNames(): array
{
    $names = Person::query()->pluck('display_name', 'id');
    $tickets = Admission::withoutBrandScope()->pluck('holder_user_id', 'id');

    return LabelJob::withoutBrandScope()->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (LabelJob $job): string => $names[$tickets[$job->admission_id]] ?? '?')->all();
}

it('queues one label job per crew ticket of the filtered list at the chosen station, in the list\'s order', function (): void {
    $brand = $this->withBrand();
    // The switch "print on check-in" does not apply to a batch (D-BDG-12).
    $s = labelBatchScene($this, $brand, stationAttributes: ['print_on_check_in' => false]);

    $this->actingAs($s['admin'])
        ->post(labelBatchUrl($s['operator'], $s['eventId']), ['stationId' => $s['station']->id, 'scope' => 'listed', 'ticket_type' => 'crew'])
        ->assertRedirect();

    $jobs = LabelJob::withoutBrandScope()->get();

    expect($jobs)->toHaveCount(3)
        ->and($jobs->pluck('kind')->unique()->all())->toBe([LabelJobKind::Reprint])
        ->and($jobs->pluck('status')->unique()->all())->toBe([LabelJobStatus::Pending])
        ->and($jobs->pluck('label_station_id')->unique()->all())->toBe([$s['station']->id])
        ->and($jobs->pluck('requested_by_user_id')->unique()->all())->toBe([$s['admin']->id])
        ->and($jobs->pluck('admission_id')->sort()->values()->all())->toBe(collect($s['crew'])->pluck('id')->sort()->values()->all())
        ->and(labelBatchJobNames())->toBe(['Anna', 'Mia', 'Zora']);
});

it('prints the whole list as the staff chose it, the visitor included, when the list is not narrowed', function (): void {
    $brand = $this->withBrand();
    $s = labelBatchScene($this, $brand);

    $this->actingAs($s['admin'])
        ->post(labelBatchUrl($s['operator'], $s['eventId']), ['stationId' => $s['station']->id, 'scope' => 'listed'])
        ->assertRedirect();

    expect(LabelJob::withoutBrandScope()->count())->toBe(4);
});

it('queues only the missing labels: none printed, none already waiting', function (): void {
    $brand = $this->withBrand();
    $s = labelBatchScene($this, $brand);
    BadgeIssuance::factory()->create(['admission_id' => $s['crew']['Anna']->id, 'medium' => 'label', 'route' => 'entrance']);
    // A waiting job counts as queued, a failed or expired one does not.
    LabelJob::factory()->create(['label_station_id' => $s['station']->id, 'event_id' => $s['eventId'], 'admission_id' => $s['crew']['Mia']->id, 'status' => LabelJobStatus::Pending]);
    // A printed A6 is no label.
    BadgeIssuance::factory()->create(['admission_id' => $s['crew']['Zora']->id, 'medium' => 'a6', 'route' => 'download']);
    $before = LabelJob::withoutBrandScope()->count();

    $this->actingAs($s['admin'])
        ->post(labelBatchUrl($s['operator'], $s['eventId']), ['stationId' => $s['station']->id, 'scope' => 'pending', 'ticket_type' => 'crew'])
        ->assertRedirect();

    $new = LabelJob::withoutBrandScope()->where('kind', LabelJobKind::Reprint)->get();

    expect(LabelJob::withoutBrandScope()->count() - $before)->toBe(1)
        ->and($new->pluck('admission_id')->all())->toBe([$s['crew']['Zora']->id]);

    // Nothing is missing any more: a second print has nothing to print, and says so.
    $this->actingAs($s['admin'])
        ->post(labelBatchUrl($s['operator'], $s['eventId']), ['stationId' => $s['station']->id, 'scope' => 'pending', 'ticket_type' => 'crew'])
        ->assertSessionHasErrors('scope');
    expect(LabelJob::withoutBrandScope()->count() - $before)->toBe(1);
});

it('skips tickets that are not valid, as the single reprint refuses them', function (): void {
    $brand = $this->withBrand();
    $s = labelBatchScene($this, $brand);
    $s['crew']['Mia']->forceFill(['state' => AdmissionState::Revoked])->save();

    $this->actingAs($s['admin'])
        ->post(labelBatchUrl($s['operator'], $s['eventId']), ['stationId' => $s['station']->id, 'scope' => 'listed', 'ticket_type' => 'crew'])
        ->assertRedirect();

    expect(labelBatchJobNames())->toBe(['Anna', 'Zora']);
});

it('refuses a station of another event, a revoked one and one that prints A6 only', function (): void {
    $brand = $this->withBrand();
    $s = labelBatchScene($this, $brand);
    $foreign = LabelStation::factory()->create();
    $revoked = LabelStation::factory()->revoked()->create(['event_id' => $s['eventId']]);
    $a6Only = LabelStation::factory()->create(['event_id' => $s['eventId'], 'prints' => ['a6']]);
    $url = labelBatchUrl($s['operator'], $s['eventId']);

    $this->actingAs($s['admin'])->post($url, ['stationId' => $foreign->id, 'scope' => 'listed'])->assertNotFound();
    $this->actingAs($s['admin'])->post($url, ['stationId' => $revoked->id, 'scope' => 'listed'])->assertNotFound();
    $this->actingAs($s['admin'])->post($url, ['stationId' => $a6Only->id, 'scope' => 'listed'])->assertSessionHasErrors('stationId');

    // The Action itself refuses a station of another event whatever the controller did.
    $dispatcher = app(ActionDispatcher::class)->as(Actor::system('admission:test'));
    $summary = EventSummary::withoutBrandScope()->where('event_id', $s['eventId'])->sole();

    expect(fn () => $dispatcher->dispatch(RequestLabelBatch::class, $summary, $foreign, [$s['visitor']->id], false, (string) Str::ulid()))
        ->toThrow(ValidationException::class)
        ->and(LabelJob::withoutBrandScope()->count())->toBe(0);
});

it('refuses a batch without print-badge, and needs the attendee list too', function (): void {
    $brand = $this->withBrand();
    $s = labelBatchScene($this, $brand, ['platform.access-admin', 'admission.check-in-attendees']);
    $url = labelBatchUrl($s['operator'], $s['eventId']);

    $this->actingAs($s['admin'])->post($url, ['stationId' => $s['station']->id, 'scope' => 'listed'])->assertForbidden();

    [$operator, $printer] = entranceConsole($brand, ['platform.access-admin', 'admission.print-badge'], $s['operator'], 'admin.label-batch-nolist.test');

    $this->actingAs($printer)->post(labelBatchUrl($operator, $s['eventId']), ['stationId' => $s['station']->id, 'scope' => 'listed'])->assertForbidden();
    expect(LabelJob::withoutBrandScope()->count())->toBe(0);
});

it('takes at most 300 labels per batch and says so', function (): void {
    $brand = $this->withBrand();
    $s = labelBatchScene($this, $brand);
    Admission::factory()->count(300)->create(['event_id' => $s['eventId'], 'role' => 'crew', 'registration_id' => null, 'state' => AdmissionState::Assigned]);
    // 3 crew + 300 more + the visitor: 304 in all.

    $this->actingAs($s['admin'])
        ->post(labelBatchUrl($s['operator'], $s['eventId']), ['stationId' => $s['station']->id, 'scope' => 'listed'])
        ->assertRedirect();

    expect(LabelJob::withoutBrandScope()->count())->toBe(300);
    $entry = AuditLogEntry::query()->where('action', 'admission.label-batch-requested')->sole();
    expect($entry->context['count'])->toBe(300)->and($entry->context['limited'])->toBeTrue();

    $this->actingAs($s['admin'])->get(attendeeListUrl($s['operator'], $s['eventId']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->missing('labelBatch')
        ->reloadOnly('labelBatch', fn (Assert $plan) => $plan
            ->where('labelBatch.limit', 300)
            ->where('labelBatch.listed', 300)
            ->where('labelBatch.listedLimited', true)));
});

it('names what each button would print when the dialog asks, for the list as filtered', function (): void {
    $brand = $this->withBrand();
    $s = labelBatchScene($this, $brand);
    BadgeIssuance::factory()->create(['admission_id' => $s['crew']['Anna']->id, 'medium' => 'label', 'route' => 'entrance']);
    $url = attendeeListUrl($s['operator'], $s['eventId'], ['ticket_type' => 'crew']);

    $this->actingAs($s['admin'])->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('labelStations', 1)
        ->where('labelStations.0.online', true)
        ->where('labelStations.0.printsLabels', true)
        ->missing('labelBatch')
        ->reloadOnly('labelBatch', fn (Assert $plan) => $plan
            ->where('labelBatch.listed', 3)
            ->where('labelBatch.missing', 2)
            ->where('labelBatch.listedLimited', false)
            ->where('labelBatch.missingLimited', false)
            ->where('labelBatch.limit', 300)));
});

it('writes one audit entry for the batch with the count and the station, not one per ticket', function (): void {
    $brand = $this->withBrand();
    $s = labelBatchScene($this, $brand);

    $this->actingAs($s['admin'])
        ->post(labelBatchUrl($s['operator'], $s['eventId']), ['stationId' => $s['station']->id, 'scope' => 'pending', 'ticket_type' => 'crew'])
        ->assertRedirect();

    $entries = AuditLogEntry::query()->where('action', 'like', 'admission.label%')->get();

    expect($entries)->toHaveCount(1)
        ->and($entries->first()->action)->toBe('admission.label-batch-requested')
        ->and($entries->first()->subject_id)->toBe($s['eventId'])
        ->and($entries->first()->actor_user_id)->toBe($s['admin']->id)
        ->and($entries->first()->context)->toMatchArray(['count' => 3, 'station_id' => $s['station']->id, 'label' => $s['station']->label, 'only_missing' => true, 'limited' => false]);
});

it('queues nothing and audits nothing when the list has no printable ticket', function (): void {
    $brand = $this->withBrand();
    $s = labelBatchScene($this, $brand);

    $this->actingAs($s['admin'])
        ->post(labelBatchUrl($s['operator'], $s['eventId']), ['stationId' => $s['station']->id, 'scope' => 'listed', 'search' => 'nobody-of-this-name'])
        ->assertSessionHasErrors('scope');

    expect(LabelJob::withoutBrandScope()->count())->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'admission.label-batch-requested')->count())->toBe(0);
});

it('queues only the crew ticket of a person who also holds a guest ticket, and never a removed crew member\'s', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $station = LabelStation::factory()->create(['event_id' => $eventId]);
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.print-badge', 'admission.check-in-attendees']);

    // Crew tickets as the crew list issues them: role `crew`, no registration.
    $both = ticketPerson(['display_name' => 'Doppelt']);
    $solo = ticketPerson(['display_name' => 'Nur Crew']);
    $removed = ticketPerson(['display_name' => 'Entfernt']);
    $crewBoth = app(IssueCrewAdmission::class)->handle($eventId, $brand->id, $both->id);
    $crewSolo = app(IssueCrewAdmission::class)->handle($eventId, $brand->id, $solo->id);
    $crewRemoved = app(IssueCrewAdmission::class)->handle($eventId, $brand->id, $removed->id);
    $crewRemoved->forceFill(['state' => AdmissionState::Revoked])->save();
    // The same person also bought a ticket: two rows in the list.
    $guest = attendeeTicket($brand, $eventId, $both, typeName: 'Weekend Pass');

    $this->actingAs($admin)
        ->post(labelBatchUrl($operator, $eventId), ['stationId' => $station->id, 'scope' => 'listed', 'ticket_type' => 'crew'])
        ->assertRedirect();

    $queued = LabelJob::withoutBrandScope()->pluck('admission_id')->sort()->values()->all();

    expect($queued)->toBe(collect([$crewBoth->id, $crewSolo->id])->sort()->values()->all())
        ->and($queued)->not->toContain($guest->id)->not->toContain($crewRemoved->id)
        // D-BDG-09: the crew label shows the role as the ticket type.
        ->and(app(BadgeFieldsResolver::class)->ticketTypeOf($crewSolo))->toBe('crew');
});
