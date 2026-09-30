<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Compliance\Models\AuditLogEntry;

it('refuses a search without a device token', function (): void {
    $this->withBrand();

    $this->getJson('/api/entrance/search?q=erika')->assertUnauthorized();
});

it('answers the hits for the device event with no-store', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $erika = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau', 'erika-m');
    entranceSearchTicket((string) Str::ulid(), 'Erika Elsewhere');

    $response = $this->getJson('/api/entrance/search?q=erika', entranceTestHeaders($lane['token']))
        ->assertOk()
        ->assertJsonCount(1, 'results')
        ->assertJsonPath('results.0.admissionId', $erika->id)
        ->assertJsonPath('results.0.displayName', 'Erika Musterfrau')
        ->assertJsonPath('results.0.handle', 'erika-m')
        ->assertJsonPath('results.0.state', 'valid')
        ->assertJsonPath('results.0.inside', false)
        ->assertJsonStructure(['results' => [['admissionId', 'displayName', 'handle', 'ticketReference', 'typeLabel', 'state', 'inside', 'owedChecks']]]);

    // Symfony appends `private` to a bare no-store; both are fine, the point
    // is that no cache may keep names.
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('finds a ticket by a reference typed with a space and in lower case', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $target = entranceSearchTicket($lane['eventId'], 'Erika Musterfrau', overrides: ['id' => '01j8x3q4r5s6t7v8w9ab12cd34']);

    $this->getJson('/api/entrance/search?q='.urlencode('ab12 cd34'), entranceTestHeaders($lane['token']))
        ->assertOk()
        ->assertJsonPath('results.0.admissionId', $target->id)
        ->assertJsonPath('results.0.ticketReference', 'AB12-CD34');
});

it('refuses a query shorter than three characters and audits nothing for it', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();

    $this->getJson('/api/entrance/search?q=ab', entranceTestHeaders($lane['token']))->assertUnprocessable();
    $this->getJson('/api/entrance/search', entranceTestHeaders($lane['token']))->assertUnprocessable();

    expect(AuditLogEntry::query()->where('action', 'admission.entrance-search')->count())->toBe(0);
});

it('audits each search with the device, the name tag and the number of hits — never the query', function (): void {
    $brand = $this->withBrand();
    $lane = entranceTestLane();
    entranceSearchTicket($lane['eventId'], 'Confidential Person One');
    entranceSearchTicket($lane['eventId'], 'Confidential Person Two');
    // The name tag is resolved like on a scan (Task 3.3's `OperatorAttribution`):
    // the id is kept only for crew of this event, so the operator is a crew person.
    $crew = ticketPerson();
    app(IssueCrewAdmission::class)->handle('asg-search-1', $lane['eventId'], $brand->id, $crew->id, 'crew');
    $operatorId = $crew->id;

    $this->getJson('/api/entrance/search?'.http_build_query([
        'q' => 'confidential',
        'operator_user_id' => $operatorId,
        'operator_label' => 'Kai (Tür 2)',
    ]), entranceTestHeaders($lane['token']))->assertOk();

    $this->getJson('/api/entrance/search?q=nobodyhasthisname', entranceTestHeaders($lane['token']))->assertOk();

    // A forged id (not crew of this event) is dropped with its label.
    $this->getJson('/api/entrance/search?'.http_build_query([
        'q' => 'nobodyhasthisname',
        'operator_user_id' => ticketPerson()->id,
        'operator_label' => 'Forged',
    ]), entranceTestHeaders($lane['token']))->assertOk();

    $entries = AuditLogEntry::query()->where('action', 'admission.entrance-search')->orderBy('occurred_at')->orderBy('id')->get();

    // Derivation: three successful searches, so three entries; the first found
    // both tickets (2 hits) under a crew operator (a crew id stores the id
    // alone, so its label is null), the second found none and carried no name
    // tag, the third carried a forged id and lost the whole claim.
    expect($entries)->toHaveCount(3)
        ->and($entries[0]->subject_id)->toBe($lane['device']->id)
        ->and($entries[0]->brand_id)->toBe($brand->id)
        ->and($entries[0]->actor_user_id)->toBeNull()
        ->and($entries[0]->context['result_count'])->toBe(2)
        ->and($entries[0]->context['operator_user_id'])->toBe($operatorId)
        ->and($entries[0]->context['operator_label'])->toBeNull()
        ->and($entries[0]->context['device_id'])->toBe($lane['device']->id)
        ->and($entries[1]->context['result_count'])->toBe(0)
        ->and($entries[1]->context['operator_user_id'])->toBeNull()
        ->and($entries[2]->context['operator_user_id'])->toBeNull()
        ->and($entries[2]->context['operator_label'])->toBeNull();

    $stored = json_encode($entries->map->getAttributes()->all(), JSON_THROW_ON_ERROR);

    expect($stored)->not->toContain('confidential')
        ->and($stored)->not->toContain('nobodyhasthisname')
        ->and($stored)->not->toContain('Confidential');
});

it('limits a device to thirty searches a minute and answers 429 after that', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $other = entranceTestLane();

    foreach (range(1, 30) as $n) {
        $this->getJson('/api/entrance/search?q=abcdef', entranceTestHeaders($lane['token']))->assertOk();
    }

    $this->getJson('/api/entrance/search?q=abcdef', entranceTestHeaders($lane['token']))->assertStatus(429);

    // The budget is per device: another lane is unaffected.
    $this->getJson('/api/entrance/search?q=abcdef', entranceTestHeaders($other['token']))->assertOk();

    // Derivation: 30 answered on the first lane + 1 answered on the second = 31
    // audit rows; the refused 31st request never reached the controller.
    expect(AuditLogEntry::query()->where('action', 'admission.entrance-search')->count())->toBe(31);
});

it('answers 401 to a revoked device before the search runs', function (): void {
    $this->withBrand();
    $plain = Str::random(48);
    EntranceDevice::factory()->withToken($plain)->revoked()->create();

    $this->getJson('/api/entrance/search?q=erika', entranceTestHeaders($plain))->assertUnauthorized();
});

it('refuses a query that is under three characters once the @ sigil is dropped, and audits nothing', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();

    foreach (['@ab', '@@@', ' ab ', '  @a  '] as $query) {
        $this->getJson('/api/entrance/search?q='.urlencode($query), entranceTestHeaders($lane['token']))->assertUnprocessable();
    }

    expect(AuditLogEntry::query()->where('action', 'admission.entrance-search')->count())->toBe(0);
});

it('marks every answer of the device API no-store: 200, 422, 429, 401 and another route', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $headers = entranceTestHeaders($lane['token']);

    expect($this->getJson('/api/entrance/search?q=abcdef', $headers)->assertOk()->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->getJson('/api/entrance/search?q=ab', $headers)->assertUnprocessable()->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->getJson('/api/entrance/search?q=abcdef')->assertUnauthorized()->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->getJson('/api/entrance/delta', $headers)->assertOk()->headers->get('Cache-Control'))->toContain('no-store');

    // The 200 and the 422 above both count against the budget (throttle runs before validation): 2 + 28 = 30; the next is refused.
    foreach (range(1, 28) as $n) {
        $this->getJson('/api/entrance/search?q=abcdef', $headers)->assertOk();
    }

    expect($this->getJson('/api/entrance/search?q=abcdef', $headers)->assertStatus(429)->headers->get('Cache-Control'))->toContain('no-store');
});
