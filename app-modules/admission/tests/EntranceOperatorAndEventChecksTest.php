<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Admission\Actions\IssueAdmissionToken;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Actions\RotateEntranceSigningKey;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Platform\Models\Brand;

/**
 * Name tag and event-wide check answers on the scan upload (#328, spec §5.3,
 * D-ENT-02, D-ENT-05). Helpers prefixed `operatorScan*` (.ai/rules/tests.md).
 *
 * @return array{lane: array, token: string, admission: Admission}
 */
function operatorScanSetup(Brand $brand): array
{
    app(RotateEntranceSigningKey::class)->handle($brand->id);

    $lane = entranceTestLane();
    $admission = Admission::factory()->create(['event_id' => $lane['eventId']]);

    return ['lane' => $lane, 'token' => app(IssueAdmissionToken::class)->current($admission), 'admission' => $admission];
}

it('stores a crew member as the operator of an accepted scan', function (): void {
    ['lane' => $lane, 'token' => $token] = operatorScanSetup($this->withBrand());
    $person = ticketPerson();
    app(IssueCrewAdmission::class)->handle('asg-op-1', $lane['eventId'], $lane['device']->brand_id, $person->id, 'crew');

    $this->postJson('/api/entrance/scans', ['scans' => [[
        'token' => $token,
        'client_scan_id' => 'op-1',
        'operator_user_id' => $person->id,
    ]]], entranceTestHeaders($lane['token']))
        ->assertOk()
        ->assertJsonPath('accepted', 1);

    $row = CheckIn::query()->where('client_scan_id', 'op-1')->sole();

    expect($row->operator_user_id)->toBe($person->id)
        ->and($row->operator_label)->toBeNull();
});

it('keeps the operator id of crew whose badge was revoked after the tablet fetched its list', function (): void {
    ['lane' => $lane, 'token' => $token] = operatorScanSetup($this->withBrand());
    $person = ticketPerson();
    $crew = app(IssueCrewAdmission::class)->handle('asg-op-2', $lane['eventId'], $lane['device']->brand_id, $person->id, 'crew');
    $crew->forceFill(['state' => AdmissionState::Revoked])->save();

    $this->postJson('/api/entrance/scans', ['scans' => [[
        'token' => $token, 'client_scan_id' => 'op-2', 'operator_user_id' => $person->id,
    ]]], entranceTestHeaders($lane['token']))->assertOk();

    // Derivation: the scan was made while the badge was live; dropping the id
    // now would erase who let the guest in.
    expect(CheckIn::query()->where('client_scan_id', 'op-2')->sole()->operator_user_id)->toBe($person->id);
});

it('drops an operator id that is not crew of this event, and its label with it', function (): void {
    ['lane' => $lane, 'token' => $token] = operatorScanSetup($this->withBrand());
    $stranger = ticketPerson();

    $this->postJson('/api/entrance/scans', ['scans' => [[
        'token' => $token, 'client_scan_id' => 'op-3', 'operator_user_id' => $stranger->id, 'operator_label' => 'Forged',
    ]]], entranceTestHeaders($lane['token']))->assertOk()->assertJsonPath('accepted', 1);

    // Derivation: the id names nobody on this event's crew, so nothing about
    // the operator is trusted — the scan itself is still recorded.
    $row = CheckIn::query()->where('client_scan_id', 'op-3')->sole();
    expect($row->operator_user_id)->toBeNull()
        ->and($row->operator_label)->toBeNull();
});

it('stores a trimmed free-text label when no user id is sent', function (): void {
    ['lane' => $lane, 'token' => $token] = operatorScanSetup($this->withBrand());

    $this->postJson('/api/entrance/scans', ['scans' => [[
        'token' => $token, 'client_scan_id' => 'op-4', 'operator_label' => '  Kim from the bar  ',
    ]]], entranceTestHeaders($lane['token']))->assertOk();

    $row = CheckIn::query()->where('client_scan_id', 'op-4')->sole();
    expect($row->operator_label)->toBe('Kim from the bar')
        ->and($row->operator_user_id)->toBeNull();
});

it('records the operator on a rejected scan too', function (): void {
    ['lane' => $lane] = operatorScanSetup($this->withBrand());

    $this->postJson('/api/entrance/scans', ['scans' => [[
        'token' => 'KVX1.nope.body.sig', 'client_scan_id' => 'op-5', 'operator_label' => 'Kim',
    ]]], entranceTestHeaders($lane['token']))->assertOk()->assertJsonPath('rejected', 1);

    expect(CheckIn::query()->where('client_scan_id', 'op-5')->sole()->operator_label)->toBe('Kim');
});

it('refuses a label over 60 characters, a malformed user id and an unknown check source', function (): void {
    ['lane' => $lane, 'token' => $token] = operatorScanSetup($this->withBrand());
    $scan = ['token' => $token, 'client_scan_id' => 'op-6'];

    $this->postJson('/api/entrance/scans', ['scans' => [$scan + ['operator_label' => str_repeat('a', 61)]]], entranceTestHeaders($lane['token']))
        ->assertUnprocessable()->assertJsonValidationErrors(['scans.0.operator_label']);
    $this->postJson('/api/entrance/scans', ['scans' => [$scan + ['operator_user_id' => 'not-a-ulid']]], entranceTestHeaders($lane['token']))
        ->assertUnprocessable()->assertJsonValidationErrors(['scans.0.operator_user_id']);
    $this->postJson('/api/entrance/scans', ['scans' => [$scan + ['conditions_checked' => [['key' => 'a', 'outcome' => 'confirmed', 'source' => 'made-up']]]]], entranceTestHeaders($lane['token']))
        ->assertUnprocessable()->assertJsonValidationErrors(['scans.0.conditions_checked.0.source']);

    expect(CheckIn::query()->count())->toBe(0);
});

it('stores event-check answers on the row but keeps them out of AdmissionCheckedIn', function (): void {
    Event::fake([AdmissionCheckedIn::class]);
    ['lane' => $lane, 'token' => $token, 'admission' => $admission] = operatorScanSetup($this->withBrand());
    $wristband = '01j0000000000000000wristb1';

    $this->postJson('/api/entrance/scans', ['scans' => [[
        'token' => $token,
        'client_scan_id' => 'ev-1',
        'conditions_checked' => [
            ['key' => 'student', 'outcome' => 'confirmed'],
            ['key' => $wristband, 'outcome' => 'refused', 'source' => 'event'],
        ],
    ]]], entranceTestHeaders($lane['token']))->assertOk()->assertJsonPath('accepted', 1);

    // Derivation: the row is the audit record, so it keeps both answers (a
    // type answer without `source`, as before, and the event answer tagged);
    // the contract event feeds Registration and carries only the type answer
    // in the old `{key, outcome}` shape. jsonb reorders keys, hence toEqual.
    expect(CheckIn::query()->where('client_scan_id', 'ev-1')->sole()->conditions_checked)->toEqual([
        ['key' => 'student', 'outcome' => 'confirmed'],
        ['key' => $wristband, 'source' => 'event', 'outcome' => 'refused'],
    ]);

    Event::assertDispatched(AdmissionCheckedIn::class, fn (AdmissionCheckedIn $e): bool => $e->admissionId === $admission->id
        && $e->conditionsChecked === [['key' => 'student', 'outcome' => 'confirmed']]);
});

it('does not overwrite the operator when a scan is replayed', function (): void {
    ['lane' => $lane, 'token' => $token] = operatorScanSetup($this->withBrand());
    $scan = ['token' => $token, 'client_scan_id' => 'op-7', 'operator_label' => 'Kim'];

    $this->postJson('/api/entrance/scans', ['scans' => [$scan]], entranceTestHeaders($lane['token']))->assertOk();
    $this->postJson('/api/entrance/scans', ['scans' => [array_merge($scan, ['operator_label' => 'Someone else'])]], entranceTestHeaders($lane['token']))
        ->assertOk()
        ->assertJsonPath('duplicates', 1);

    expect(CheckIn::query()->where('client_scan_id', 'op-7')->sole()->operator_label)->toBe('Kim');
});
