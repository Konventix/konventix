<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Admission\Actions\IssueAdmissionToken;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Actions\RotateEntranceSigningKey;
use Konventix\Admission\Models\Admission;

beforeEach(function (): void {
    // Travel first: a key rotated at the real clock is not active yet at a
    // pinned instant that lies before it.
    $this->travelTo(CarbonImmutable::parse('2026-10-16 12:30:00', 'UTC'));
    $this->brand = $this->withBrand();
    app(RotateEntranceSigningKey::class)->handle($this->brand->id);
    $this->lane = entranceTestLane();
    $this->headers = entranceTestHeaders($this->lane['token']);
});

it('rejects a request with no bearer token', function (): void {
    $this->postJson('/api/entrance/cancellations', ['cancellations' => []])->assertStatus(401);
});

it('undoes a scan the same device uploaded and tells the feed', function (): void {
    $admission = Admission::factory()->create(['event_id' => $this->lane['eventId']]);
    $token = app(IssueAdmissionToken::class)->current($admission);

    $this->postJson('/api/entrance/scans', ['scans' => [[
        'token' => $token,
        'client_scan_id' => 'scan-1',
        'scanned_at' => '2026-10-16T10:00:00+00:00',
    ]]], $this->headers)->assertOk()->assertJsonPath('accepted', 1);

    $this->postJson('/api/entrance/cancellations', ['cancellations' => [[
        'client_cancel_id' => 'cancel-1',
        'client_scan_id' => 'scan-1',
        'requested_at' => '2026-10-16T10:02:00+00:00',
    ]]], $this->headers)
        ->assertOk()
        ->assertJsonPath('cancelled', 1)
        ->assertJsonPath('refused', 0)
        ->assertJsonPath('results.0', ['client_cancel_id' => 'cancel-1', 'result' => 'cancelled', 'reason' => null]);

    // Derivation: the admission's only `in` row is undone, so the feed carries one check_in_cancelled entry after the checked_in one.
    $kinds = collect($this->getJson('/api/entrance/delta?since=0', $this->headers)->json('entries'))
        ->where('admission_id', $admission->id)->pluck('kind')->all();
    expect($kinds)->toContain('checked_in')->and(end($kinds))->toBe('check_in_cancelled');
});

it('answers every item in order, refusals included, and replays idempotently', function (): void {
    $admission = Admission::factory()->create(['event_id' => $this->lane['eventId']]);
    cancelTestCheckIn($this->lane, $admission, '2026-10-16T10:00:00+00:00', 'in', ['client_scan_id' => 'good']);
    cancelTestCheckIn($this->lane, $admission, '2026-10-16T10:00:00+00:00', 'in', ['client_scan_id' => 'late']);

    $payload = ['cancellations' => [
        ['client_cancel_id' => 'c-good', 'client_scan_id' => 'good', 'requested_at' => '2026-10-16T10:01:00+00:00'],
        ['client_cancel_id' => 'c-late', 'client_scan_id' => 'late', 'requested_at' => '2026-10-16T10:09:00+00:00'],
        ['client_cancel_id' => 'c-none', 'client_scan_id' => 'missing', 'requested_at' => '2026-10-16T10:01:00+00:00'],
    ]];

    $first = $this->postJson('/api/entrance/cancellations', $payload, $this->headers)->assertOk();
    // Derivation: one undone, one 9 minutes after its scan (too_late), one unknown (not_found).
    expect($first->json('cancelled'))->toBe(1)->and($first->json('refused'))->toBe(2)
        ->and(array_column($first->json('results'), 'reason'))->toBe([null, 'too_late', 'not_found']);

    // A retry after a lost response gets the same verdicts and writes nothing new.
    $second = $this->postJson('/api/entrance/cancellations', $payload, $this->headers)->assertOk();
    expect($second->json('results'))->toBe($first->json('results'));
});

it('validates the batch', function (): void {
    $this->postJson('/api/entrance/cancellations', [], $this->headers)->assertStatus(422);
    $this->postJson('/api/entrance/cancellations', ['cancellations' => [['client_scan_id' => 's']]], $this->headers)->assertStatus(422);
    $this->postJson('/api/entrance/cancellations', ['cancellations' => [[
        'client_cancel_id' => 'c', 'client_scan_id' => 's', 'requested_at' => '2026-10-16T10:01:00+00:00',
        'operator_label' => str_repeat('x', 61),
    ]]], $this->headers)->assertStatus(422);

    $tooMany = array_map(fn (int $i): array => [
        'client_cancel_id' => "c{$i}", 'client_scan_id' => "s{$i}", 'requested_at' => '2026-10-16T10:01:00+00:00',
    ], range(1, 501));
    $this->postJson('/api/entrance/cancellations', ['cancellations' => $tooMany], $this->headers)->assertStatus(422);
});

it('records the crew member and the free-text name tag of the undo', function (): void {
    $admission = Admission::factory()->create(['event_id' => $this->lane['eventId']]);
    $row = cancelTestCheckIn($this->lane, $admission, '2026-10-16T10:00:00+00:00');
    $free = cancelTestCheckIn($this->lane, $admission, '2026-10-16T10:00:00+00:00', 'in', ['client_scan_id' => 'free-text']);
    // Resolved like on a scan (Task 3.3's `OperatorAttribution`): a crew person keeps the id alone.
    $crew = ticketPerson();
    app(IssueCrewAdmission::class)->handle('asg-cancel-1', $this->lane['eventId'], $this->brand->id, $crew->id, 'crew');

    $this->postJson('/api/entrance/cancellations', ['cancellations' => [
        [
            'client_cancel_id' => 'c1', 'client_scan_id' => $row->client_scan_id, 'requested_at' => '2026-10-16T10:01:00+00:00',
            'operator_user_id' => $crew->id, 'operator_label' => 'Kim',
        ],
        [
            'client_cancel_id' => 'c2', 'client_scan_id' => 'free-text', 'requested_at' => '2026-10-16T10:01:00+00:00',
            'operator_label' => 'Kim',
        ],
    ]], $this->headers)->assertOk();

    // Derivation: a crew id is stored alone (its label dropped); free text is kept as typed.
    expect($row->fresh()->cancelled_by_operator_user_id)->toBe($crew->id)
        ->and($row->fresh()->cancelled_by_operator_label)->toBeNull()
        ->and($free->fresh()->cancelled_by_operator_user_id)->toBeNull()
        ->and($free->fresh()->cancelled_by_operator_label)->toBe('Kim');
});

it('drops an operator id that is not crew of this event, and its label with it', function (): void {
    $admission = Admission::factory()->create(['event_id' => $this->lane['eventId']]);
    $row = cancelTestCheckIn($this->lane, $admission, '2026-10-16T10:00:00+00:00');

    $this->postJson('/api/entrance/cancellations', ['cancellations' => [[
        'client_cancel_id' => 'c-forged', 'client_scan_id' => $row->client_scan_id, 'requested_at' => '2026-10-16T10:01:00+00:00',
        'operator_user_id' => ticketPerson()->id, 'operator_label' => 'Forged',
    ]]], $this->headers)->assertOk()->assertJsonPath('cancelled', 1);

    expect($row->fresh()->cancelled_by_operator_user_id)->toBeNull()
        ->and($row->fresh()->cancelled_by_operator_label)->toBeNull();
});
