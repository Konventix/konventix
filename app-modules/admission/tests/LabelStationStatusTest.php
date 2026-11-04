<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Actions\CreateLabelStation;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Enums\PrinterState;
use Konventix\Admission\Models\BadgeIssuance;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;
use Konventix\Compliance\Models\AuditLogEntry;

/**
 * The label station's status report and API version (label-station#3 and #4),
 * what the console makes of it, and the audit trail and metrics of the Label
 * stations tab (#655).
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

function statusReport(array $overrides = []): array
{
    return array_merge([
        'client_version' => '1.1.0',
        'printer_state' => 'idle',
        'labels_remaining' => null,
        'detail' => null,
    ], $overrides);
}

it('carries api_version on ping and on the station object of jobs', function (): void {
    $scene = labelStationScene($this->withBrand());

    $this->getJson('/api/label-station/ping', labelStationHeaders($scene['token']))->assertOk()->assertJsonPath('station.api_version', 1);
    $this->getJson('/api/label-station/jobs', labelStationHeaders($scene['token']))->assertOk()->assertJsonPath('station.api_version', 1);
});

it('stores the last status report on the station and answers 204', function (): void {
    $scene = labelStationScene($this->withBrand());

    $this->postJson('/api/label-station/status', statusReport(['printer_state' => 'printing', 'labels_remaining' => 42, 'detail' => 'printer dymo now printing']), labelStationHeaders($scene['token']))
        ->assertNoContent();

    $station = $scene['station']->fresh();
    expect($station->client_version)->toBe('1.1.0')
        ->and($station->printer_state)->toBe(PrinterState::Printing)
        ->and($station->labels_remaining)->toBe(42)
        ->and($station->status_detail)->toBe('printer dymo now printing')
        ->and($station->status_reported_at?->equalTo(now()))->toBeTrue()
        ->and($station->last_seen_at?->equalTo(now()))->toBeTrue();

    // Only the latest report is kept: nulls overwrite.
    $this->travel(1)->minutes();
    $this->postJson('/api/label-station/status', statusReport(['printer_state' => 'stopped']), labelStationHeaders($scene['token']))->assertNoContent();

    $station = $scene['station']->fresh();
    expect($station->printer_state)->toBe(PrinterState::Stopped)
        ->and($station->labels_remaining)->toBeNull()
        ->and($station->status_detail)->toBeNull();
});

it('needs the station token', function (): void {
    $scene = labelStationScene($this->withBrand(), ['revoked_at' => now()]);

    $this->postJson('/api/label-station/status', statusReport())->assertStatus(401);
    $this->postJson('/api/label-station/status', statusReport(), labelStationHeaders($scene['token']))->assertStatus(401);
    expect($scene['station']->fresh()->status_reported_at)->toBeNull();
});

it('validates the report', function (array $body, string $field): void {
    $scene = labelStationScene($this->withBrand());

    $this->postJson('/api/label-station/status', statusReport($body), labelStationHeaders($scene['token']))
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);

    expect($scene['station']->fresh()->status_reported_at)->toBeNull();
})->with([
    'no client version' => [['client_version' => ''], 'client_version'],
    'long client version' => [['client_version' => str_repeat('1', 41)], 'client_version'],
    'unknown printer state' => [['printer_state' => 'on-fire'], 'printer_state'],
    'missing printer state' => [['printer_state' => null], 'printer_state'],
    'negative labels' => [['labels_remaining' => -1], 'labels_remaining'],
    'fractional labels' => [['labels_remaining' => 'many'], 'labels_remaining'],
    'long detail' => [['detail' => str_repeat('x', 201)], 'detail'],
]);

it('writes only the calling station', function (): void {
    $brand = $this->withBrand();
    $mine = labelStationScene($brand);
    $other = labelStationScene($brand);

    $this->postJson('/api/label-station/status', statusReport(['client_version' => '9.9.9']), labelStationHeaders($mine['token']))->assertNoContent();

    expect($mine['station']->fresh()->client_version)->toBe('9.9.9')
        ->and($other['station']->fresh()->client_version)->toBeNull();
});

it('shows the report on the tab, unknown for a station that never reported', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    LabelStation::factory()->create(['event_id' => $eventId, 'label' => 'Old client']);
    LabelStation::factory()->create(['event_id' => $eventId, 'label' => 'New client', 'last_seen_at' => now(), 'client_version' => '1.1.0', 'printer_state' => PrinterState::Idle, 'status_reported_at' => now(), 'status_detail' => 'ok']);
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)->get(entranceConsoleUrl($operator, $eventId, 'label-stations'))->assertOk()->assertInertia(function (Assert $page): void {
        $rows = collect($page->toArray()['props']['stations'])->keyBy('label');

        expect($rows['Old client']['printerState'])->toBeNull()
            ->and($rows['Old client']['clientVersion'])->toBeNull()
            ->and($rows['Old client']['warning'])->toBeNull()
            ->and($rows['New client']['printerState'])->toBe('idle')
            ->and($rows['New client']['clientVersion'])->toBe('1.1.0')
            ->and($rows['New client']['statusDetail'])->toBe('ok');
    });
});

it('warns when a station has open jobs and a stopped printer or has not been seen', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $stopped = LabelStation::factory()->create(['event_id' => $eventId, 'label' => 'Stopped', 'last_seen_at' => now(), 'printer_state' => PrinterState::Stopped]);
    $silent = LabelStation::factory()->create(['event_id' => $eventId, 'label' => 'Silent', 'last_seen_at' => now()->subMinutes(10)]);
    $never = LabelStation::factory()->create(['event_id' => $eventId, 'label' => 'Never seen']);
    $healthy = LabelStation::factory()->create(['event_id' => $eventId, 'label' => 'Healthy', 'last_seen_at' => now()->subSeconds(5), 'printer_state' => PrinterState::Idle]);
    $quiet = LabelStation::factory()->create(['event_id' => $eventId, 'label' => 'Stopped but idle', 'last_seen_at' => now(), 'printer_state' => PrinterState::Stopped]);
    $revoked = LabelStation::factory()->revoked()->create(['event_id' => $eventId, 'label' => 'Revoked', 'printer_state' => PrinterState::Stopped]);

    foreach ([$stopped, $silent, $never, $healthy, $revoked] as $station) {
        LabelJob::factory()->create(['label_station_id' => $station->id, 'event_id' => $eventId, 'created_at' => now()->subMinutes(2)]);
    }

    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)->get(entranceConsoleUrl($operator, $eventId, 'label-stations'))->assertOk()->assertInertia(function (Assert $page): void {
        $rows = collect($page->toArray()['props']['stations'])->keyBy('label');

        expect($rows['Stopped']['warning'])->toBe('printer_stopped')
            ->and($rows['Silent']['warning'])->toBe('not_seen')
            ->and($rows['Never seen']['warning'])->toBe('not_seen')
            ->and($rows['Healthy']['warning'])->toBeNull()
            ->and($rows['Stopped but idle']['warning'])->toBeNull()
            ->and($rows['Revoked']['warning'])->toBeNull();
    });
});

it('audits enrolling, moving, switching print-on-check-in and revoking with the actor', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create(['name' => 'North gate']);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, 'label-stations');

    $this->actingAs($admin)
        ->post($url, ['label' => 'Einlass Nord', 'rotate' => 90, 'expiresAt' => '2026-10-17T06:00:00+00:00'])
        ->assertSessionHasNoErrors();
    $station = LabelStation::withoutBrandScope()->sole();

    $this->actingAs($admin)->post("{$url}/{$station->id}/place", ['checkpointId' => $door->id])->assertSessionHasNoErrors();
    // The same placement again is no change.
    $this->actingAs($admin)->post("{$url}/{$station->id}/place", ['checkpointId' => $door->id])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post("{$url}/{$station->id}/print-on-check-in", ['enabled' => false])->assertRedirect();
    $this->actingAs($admin)->post("{$url}/{$station->id}/print-on-check-in", ['enabled' => false])->assertRedirect();
    $this->actingAs($admin)->post("{$url}/{$station->id}/revoke")->assertRedirect();
    $this->actingAs($admin)->post("{$url}/{$station->id}/revoke")->assertRedirect();

    $entries = AuditLogEntry::query()->where('action', 'like', 'admission.label-station.%')->orderBy('created_at')->orderBy('id')->get()->keyBy('action');

    expect($entries->keys()->sort()->values()->all())->toBe([
        'admission.label-station.enrolled',
        'admission.label-station.placed',
        'admission.label-station.print-on-check-in-changed',
        'admission.label-station.revoked',
    ])
        ->and(AuditLogEntry::query()->where('action', 'like', 'admission.label-station.%')->count())->toBe(4)
        ->and($entries->every(fn (AuditLogEntry $entry): bool => $entry->subject_id === $station->id && $entry->brand_id === $brand->id && $entry->actor_user_id === $admin->id))->toBeTrue()
        ->and($entries['admission.label-station.enrolled']->context['label'])->toBe('Einlass Nord')
        ->and($entries['admission.label-station.placed']->context['checkpoint_id'])->toBe($door->id)
        ->and($entries['admission.label-station.placed']->context['previous_checkpoint_id'])->toBeNull()
        ->and($entries['admission.label-station.print-on-check-in-changed']->context['enabled'])->toBeFalse();
});

it('never puts the token into the audit trail', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);

    $issued = app(CreateLabelStation::class)->handle($summary, 'Pi', null, 90, now()->addDay(), (string) Str::ulid());

    $entry = AuditLogEntry::query()->where('action', 'admission.label-station.enrolled')->sole();
    expect(json_encode($entry->context))->not->toContain($issued->token)
        ->and($entry->subject_id)->toBe($issued->station->id);
});

it('counts printed and failed labels once per job', function (): void {
    $scene = labelStationScene($this->withBrand());
    $printed = LabelJob::factory()->create(['label_station_id' => $scene['station']->id, 'event_id' => $scene['eventId'], 'admission_id' => $scene['admission']->id]);
    $failed = LabelJob::factory()->create(['label_station_id' => $scene['station']->id, 'event_id' => $scene['eventId'], 'admission_id' => $scene['admission']->id]);
    $headers = labelStationHeaders($scene['token']);

    $this->postJson("/api/label-station/jobs/{$printed->id}/ack", [], $headers)->assertNoContent();
    $this->postJson("/api/label-station/jobs/{$printed->id}/ack", [], $headers)->assertNoContent();
    $this->postJson("/api/label-station/jobs/{$failed->id}/fail", ['reason' => 'out of labels'], $headers)->assertNoContent();
    $this->postJson("/api/label-station/jobs/{$failed->id}/fail", ['reason' => 'out of labels'], $headers)->assertNoContent();

    $scrape = labelStationMetricsScrape();
    $slug = $scene['station']->brand->slug;

    expect($scrape)->toContain('konventix_admission_label_jobs_total{brand="'.$slug.'",outcome="printed"} 1')
        ->and($scrape)->toContain('konventix_admission_label_jobs_total{brand="'.$slug.'",outcome="failed"} 1');
});

it('exposes open jobs and stalled stations per brand, zero included', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);
    $stopped = LabelStation::factory()->create(['event_id' => $eventId, 'last_seen_at' => now(), 'printer_state' => PrinterState::Stopped]);
    $silent = LabelStation::factory()->create(['event_id' => $eventId, 'last_seen_at' => now()->subMinutes(10)]);
    LabelStation::factory()->create(['event_id' => $eventId, 'last_seen_at' => now(), 'printer_state' => PrinterState::Idle]);
    LabelJob::factory()->count(2)->create(['label_station_id' => $stopped->id, 'event_id' => $eventId, 'created_at' => now()->subMinutes(1)]);
    LabelJob::factory()->create(['label_station_id' => $silent->id, 'event_id' => $eventId, 'created_at' => now()->subMinutes(1)]);
    // Expired, printed and long-open jobs are not open.
    LabelJob::factory()->create(['label_station_id' => $silent->id, 'event_id' => $eventId, 'created_at' => now()->subMinutes(45)]);
    LabelJob::factory()->create(['label_station_id' => $silent->id, 'event_id' => $eventId, 'status' => LabelJobStatus::Printed]);

    $scrape = labelStationMetricsScrape();
    $slug = $brand->slug;

    expect($scrape)->toContain('konventix_admission_label_jobs_open{brand="'.$slug.'"} 3')
        ->and($scrape)->toContain('konventix_admission_label_stations_stalled{brand="'.$slug.'",reason="printer_stopped"} 1')
        ->and($scrape)->toContain('konventix_admission_label_stations_stalled{brand="'.$slug.'",reason="not_seen"} 1');
});

it('counts a job once when it is acknowledged after it failed and keeps the ledger line', function (): void {
    $scene = labelStationScene($this->withBrand());
    $job = LabelJob::factory()->create(['label_station_id' => $scene['station']->id, 'event_id' => $scene['eventId'], 'admission_id' => $scene['admission']->id]);
    $headers = labelStationHeaders($scene['token']);

    $this->postJson("/api/label-station/jobs/{$job->id}/fail", ['reason' => 'jam'], $headers)->assertNoContent();
    $this->postJson("/api/label-station/jobs/{$job->id}/ack", [], $headers)->assertNoContent();
    $this->postJson("/api/label-station/jobs/{$job->id}/fail", ['reason' => 'jam again'], $headers)->assertNoContent();

    $scrape = labelStationMetricsScrape();
    $slug = $scene['station']->brand->slug;

    expect($job->fresh()->status)->toBe(LabelJobStatus::Printed)
        ->and(BadgeIssuance::query()->where('admission_id', $scene['admission']->id)->count())->toBe(1)
        ->and($scrape)->toContain('konventix_admission_label_jobs_total{brand="'.$slug.'",outcome="failed"} 1')
        ->and($scrape)->not->toContain('outcome="printed"');
});

function labelStationMetricsScrape(): string
{
    refreshGaugeSnapshots();

    config()->set('health.endpoint_secret', 'metrics-test-secret');

    return test()->withHeader('Authorization', 'Bearer metrics-test-secret')->get('/metrics')->assertOk()->getContent();
}
