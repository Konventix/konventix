<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Models\BadgeIssuance;
use Konventix\Admission\Models\BadgeSetting;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;

/**
 * The label station API (#655, D-BDG-02): token auth, station isolation, data
 * minimisation, the label image, and the job lifecycle the Pi client relies on.
 */
function labelJobFor(array $scene, array $attributes = []): LabelJob
{
    return LabelJob::factory()->create(array_merge([
        'label_station_id' => $scene['station']->id,
        'event_id' => $scene['eventId'],
        'admission_id' => $scene['admission']->id,
        'kind' => LabelJobKind::First,
        'test_fields' => null,
    ], $attributes));
}

it('rejects missing, unknown, revoked and expired tokens with 401', function (): void {
    $brand = $this->withBrand();
    $revoked = labelStationScene($brand, ['revoked_at' => now()]);
    $expired = labelStationScene($brand, ['expires_at' => now()->subMinute()]);

    $this->getJson('/api/label-station/ping')->assertStatus(401)->assertJsonStructure(['message']);
    $this->getJson('/api/label-station/ping', labelStationHeaders('kls_unknown'))->assertStatus(401);
    $this->getJson('/api/label-station/ping', labelStationHeaders($revoked['token']))->assertStatus(401);
    $this->getJson('/api/label-station/ping', labelStationHeaders($expired['token']))->assertStatus(401);
});

it('does not accept an entrance device token', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();

    $this->getJson('/api/label-station/ping', labelStationHeaders($lane['token']))->assertStatus(401);
});

it('answers ping with the station and stamps last_seen_at', function (): void {
    $scene = labelStationScene($this->withBrand());

    expect($scene['station']->last_seen_at)->toBeNull();

    $this->getJson('/api/label-station/ping', labelStationHeaders($scene['token']))
        ->assertOk()
        ->assertExactJson(['station' => [
            'id' => $scene['station']->id,
            'label' => 'Einlass Nord',
            'event' => ['id' => $scene['eventId'], 'name' => 'SX31'],
            'rotate' => 90,
            'poll_seconds' => 2,
            'api_version' => 1,
        ]]);

    expect($scene['station']->fresh()->last_seen_at)->not->toBeNull();
});

it('hands out pending jobs oldest first, at most ten, and marks them fetched', function (): void {
    $scene = labelStationScene($this->withBrand());

    $jobs = collect(range(1, 12))->map(fn (int $i): LabelJob => labelJobFor($scene, ['admission_id' => ticketAdmissionFor($scene['eventId'], $scene['person'])->id, 'created_at' => now()->subMinutes(20 - $i)]));

    $response = $this->getJson('/api/label-station/jobs?wait=0', labelStationHeaders($scene['token']))->assertOk();

    expect($response->json('jobs'))->toHaveCount(10)
        ->and(collect($response->json('jobs'))->pluck('id')->all())->toBe($jobs->take(10)->pluck('id')->all())
        ->and($response->json('jobs.0.kind'))->toBe('first')
        ->and($response->json('jobs.0.label_url'))->toBe('/api/label-station/jobs/'.$jobs[0]->id.'/label.png')
        ->and($jobs[0]->fresh()->status)->toBe(LabelJobStatus::Fetched);

    // The next poll gets the remaining two, never the ten it has.
    $this->getJson('/api/label-station/jobs', labelStationHeaders($scene['token']))
        ->assertOk()
        ->assertJsonCount(2, 'jobs');
});

it('returns only what the holder enabled', function (): void {
    $scene = labelStationScene($this->withBrand(), [], ['registration_id' => null, 'role' => 'orga_team']);
    labelJobFor($scene);

    // Defaults: username, seat and ticket type on; name and handles off.
    $fields = $this->getJson('/api/label-station/jobs', labelStationHeaders($scene['token']))->json('jobs.0.fields');

    expect($fields)->toHaveKeys(['username', 'ticket_type', 'qr_url'])
        ->and($fields)->not->toHaveKeys(['name', 'social_handles', 'seat'])
        ->and($fields['username'])->toBe('Frag0r')
        ->and($fields['ticket_type'])->toBe('orga team')
        ->and($fields['qr_url'])->toEndWith('/u/Frag0r');
});

it('adds name and at most the enabled handles when the holder opted in', function (): void {
    $scene = labelStationScene($this->withBrand());
    $job = labelJobFor($scene);

    BadgeSetting::query()->create([
        'admission_id' => $scene['admission']->id,
        'holder_user_id' => $scene['person']->id,
        'fields' => ['username' => false, 'name' => true, 'seat' => false, 'ticket_type' => false, 'social_handles' => true],
    ]);

    $fields = $this->getJson('/api/label-station/jobs', labelStationHeaders($scene['token']))->json('jobs.0.fields');

    expect($fields['name'])->toBe('Max Mustermann')
        ->and($fields['social_handles'][0])->toBe(['network' => 'discord', 'handle' => 'frag0r'])
        ->and($fields)->not->toHaveKeys(['username', 'seat', 'ticket_type'])
        // The QR follows the Username switch (off here).
        ->and($fields)->not->toHaveKey('qr_url')
        ->and($job->id)->not->toBeEmpty();
});

it('delivers a fetched job again only after sixty seconds', function (): void {
    $scene = labelStationScene($this->withBrand());
    $job = labelJobFor($scene);

    $this->getJson('/api/label-station/jobs', labelStationHeaders($scene['token']))->assertJsonCount(1, 'jobs');
    $this->getJson('/api/label-station/jobs', labelStationHeaders($scene['token']))->assertJsonCount(0, 'jobs');

    $this->travel(61)->seconds();

    $this->getJson('/api/label-station/jobs', labelStationHeaders($scene['token']))
        ->assertJsonCount(1, 'jobs')
        ->assertJsonPath('jobs.0.id', $job->id);
});

it('never hands out an expired job', function (): void {
    $scene = labelStationScene($this->withBrand());
    $job = labelJobFor($scene, ['created_at' => now()->subMinutes(31)]);

    $this->getJson('/api/label-station/jobs', labelStationHeaders($scene['token']))->assertJsonCount(0, 'jobs');

    expect($job->fresh()->status)->toBe(LabelJobStatus::Expired);
});

it('serves the label as a 1-bit png in the station rotation or the requested one', function (): void {
    $scene = labelStationScene($this->withBrand());
    $job = labelJobFor($scene);
    $url = "/api/label-station/jobs/{$job->id}/label.png";

    $default = $this->get($url, labelStationHeaders($scene['token']))->assertOk()->assertHeader('Content-Type', 'image/png');
    expect(getimagesizefromstring($default->getContent())[0])->toBe(608)
        ->and(ord($default->getContent()[24]))->toBe(1);

    $straight = $this->get($url.'?rotate=0', labelStationHeaders($scene['token']))->assertOk();
    expect(array_slice(getimagesizefromstring($straight->getContent()), 0, 2))->toBe([1109, 608]);

    $this->get($url.'?rotate=45', labelStationHeaders($scene['token']))->assertStatus(422);
});

it('renders a test job from its sample fields without an admission', function (): void {
    $scene = labelStationScene($this->withBrand());
    $job = LabelJob::factory()->create([
        'label_station_id' => $scene['station']->id,
        'event_id' => $scene['eventId'],
        'test_fields' => ['username' => 'Frag0r', 'ticket_type' => 'Test'],
    ]);

    $this->getJson('/api/label-station/jobs', labelStationHeaders($scene['token']))
        ->assertJsonPath('jobs.0.kind', 'test')
        ->assertJsonPath('jobs.0.fields.username', 'Frag0r');
    $this->get("/api/label-station/jobs/{$job->id}/label.png", labelStationHeaders($scene['token']))->assertOk();
});

it('answers 410 for the label of an expired job', function (): void {
    $scene = labelStationScene($this->withBrand());
    $stale = labelJobFor($scene, ['created_at' => now()->subMinutes(31)]);
    $marked = labelJobFor($scene, ['status' => LabelJobStatus::Expired]);

    $this->get("/api/label-station/jobs/{$stale->id}/label.png", labelStationHeaders($scene['token']))->assertStatus(410);
    $this->get("/api/label-station/jobs/{$marked->id}/label.png", labelStationHeaders($scene['token']))->assertStatus(410);
});

it('isolates stations: another station\'s job is a 404 on every endpoint', function (): void {
    $brand = $this->withBrand();
    $mine = labelStationScene($brand);
    $other = labelStationScene($brand);
    $theirs = labelJobFor($other);
    $headers = labelStationHeaders($mine['token']);

    $this->get("/api/label-station/jobs/{$theirs->id}/label.png", $headers)->assertNotFound();
    $this->postJson("/api/label-station/jobs/{$theirs->id}/ack", [], $headers)->assertNotFound();
    $this->postJson("/api/label-station/jobs/{$theirs->id}/fail", ['reason' => 'x'], $headers)->assertNotFound();
    $this->getJson('/api/label-station/jobs', $headers)->assertJsonCount(0, 'jobs');

    expect($theirs->fresh()->status)->toBe(LabelJobStatus::Pending);
});

it('acknowledges idempotently and writes the ledger once, with the reprint flag from it', function (): void {
    $scene = labelStationScene($this->withBrand());
    $first = labelJobFor($scene);
    $headers = labelStationHeaders($scene['token']);

    $this->postJson("/api/label-station/jobs/{$first->id}/ack", [], $headers)->assertNoContent();
    $this->postJson("/api/label-station/jobs/{$first->id}/ack", [], $headers)->assertNoContent();

    expect($first->fresh()->status)->toBe(LabelJobStatus::Printed)
        ->and($first->fresh()->printed_at)->not->toBeNull()
        ->and(BadgeIssuance::query()->where('admission_id', $scene['admission']->id)->count())->toBe(1)
        ->and(BadgeIssuance::query()->where('admission_id', $scene['admission']->id)->first()->reprint)->toBeFalse()
        ->and(BadgeIssuance::query()->where('admission_id', $scene['admission']->id)->first()->only(['medium', 'route']))->toBe(['medium' => 'label', 'route' => 'entrance']);

    $again = labelJobFor($scene, ['kind' => LabelJobKind::Reprint]);
    $this->postJson("/api/label-station/jobs/{$again->id}/ack", [], $headers)->assertNoContent();

    expect(BadgeIssuance::query()->where('admission_id', $scene['admission']->id)->where('reprint', true)->count())->toBe(1);
});

it('writes no ledger line for a test label', function (): void {
    $scene = labelStationScene($this->withBrand());
    $job = LabelJob::factory()->create(['label_station_id' => $scene['station']->id, 'event_id' => $scene['eventId']]);

    $this->postJson("/api/label-station/jobs/{$job->id}/ack", [], labelStationHeaders($scene['token']))->assertNoContent();

    expect($job->fresh()->status)->toBe(LabelJobStatus::Printed)
        ->and(BadgeIssuance::query()->count())->toBe(0);
});

it('records a failure with its reason and keeps it at 200 characters', function (): void {
    $scene = labelStationScene($this->withBrand());
    $job = labelJobFor($scene);
    $headers = labelStationHeaders($scene['token']);

    $this->postJson("/api/label-station/jobs/{$job->id}/fail", [], $headers)->assertStatus(422);
    $this->postJson("/api/label-station/jobs/{$job->id}/fail", ['reason' => Str::repeat('x', 201)], $headers)->assertStatus(422);
    $this->postJson("/api/label-station/jobs/{$job->id}/fail", ['reason' => 'Out of labels'], $headers)->assertNoContent();

    expect($job->fresh()->status)->toBe(LabelJobStatus::Failed)
        ->and($job->fresh()->failure_reason)->toBe('Out of labels')
        ->and(BadgeIssuance::query()->count())->toBe(0);
});

it('keeps a station revoked mid-session out', function (): void {
    $scene = labelStationScene($this->withBrand());
    $headers = labelStationHeaders($scene['token']);

    $this->getJson('/api/label-station/ping', $headers)->assertOk();
    LabelStation::query()->whereKey($scene['station']->id)->update(['revoked_at' => now()]);

    $this->getJson('/api/label-station/ping', $headers)->assertStatus(401);
});

it('judges a reprint per medium: a label after an A6 is the first label, a second label is a reprint', function (): void {
    $scene = labelStationScene($this->withBrand());
    $admission = $scene['admission'];
    $ledger = app(\Konventix\Admission\Support\RecordBadgeIssuance::class);

    $a6 = $ledger->handle($admission, \Konventix\Admission\Enums\BadgeMedium::A6, \Konventix\Admission\Enums\BadgeRoute::Console, '01ARZ3NDEKTSV4RRFFQ69G5FAV');
    $first = $ledger->handle($admission, \Konventix\Admission\Enums\BadgeMedium::Label, \Konventix\Admission\Enums\BadgeRoute::Entrance);
    $second = $ledger->handle($admission, \Konventix\Admission\Enums\BadgeMedium::Label, \Konventix\Admission\Enums\BadgeRoute::Console);
    $again = $ledger->handle($admission, \Konventix\Admission\Enums\BadgeMedium::A6, \Konventix\Admission\Enums\BadgeRoute::Batch);

    expect($a6->reprint)->toBeFalse()
        ->and($a6->document_media_id)->toBe('01ARZ3NDEKTSV4RRFFQ69G5FAV')
        ->and($first->reprint)->toBeFalse()
        ->and($second->reprint)->toBeTrue()
        ->and($again->reprint)->toBeTrue();
});
