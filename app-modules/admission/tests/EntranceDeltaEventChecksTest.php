<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Platform\Models\Brand;

it('serves the event-wide checks and the crew of the device\'s own event in the delta', function (): void {
    $brand = $this->withBrand();
    $lane = entranceTestLane();
    $issue = app(IssueCrewAdmission::class);

    EntranceEventProfile::factory()->withDoorChecks([
        ['key' => '01j0000000000000000wristb1', 'label' => 'Wristband handed out', 'scope' => 'first_entry'],
        ['key' => '01j0000000000000000000bag1', 'label' => 'Bag check', 'scope' => 'every_entry'],
    ])->create(['event_id' => $lane['eventId']]);

    $kim = ticketPerson(['display_name' => 'Kim Kraft']);
    $adam = ticketPerson(['display_name' => 'Adam Aal']);
    $elsewhere = ticketPerson(['display_name' => 'Mo Elsewhere']);
    $issue->handle($lane['eventId'], $brand->getKey(), $kim->id, 'crew');
    $issue->handle($lane['eventId'], $brand->getKey(), $adam->id, 'crew');
    $issue->handle((string) Str::ulid(), $brand->getKey(), $elsewhere->id, 'crew');
    $issue->handle($lane['eventId'], Brand::factory()->create()->getKey(), ticketPerson(['display_name' => 'Ola Otherbrand'])->id, 'crew');

    $response = $this->getJson('/api/entrance/delta', entranceTestHeaders($lane['token']))->assertOk();

    // Derivation: Mo crews another event and Ola another brand, so only Adam
    // and Kim, by name; the checks come back in list order.
    $response->assertJsonPath('door_checks', [
        ['key' => '01j0000000000000000wristb1', 'label' => 'Wristband handed out', 'scope' => 'first_entry'],
        ['key' => '01j0000000000000000000bag1', 'label' => 'Bag check', 'scope' => 'every_entry'],
    ]);
    $response->assertJsonPath('crew', [
        ['user_id' => $adam->id, 'display_name' => 'Adam Aal'],
        ['user_id' => $kim->id, 'display_name' => 'Kim Kraft'],
    ]);
});

it('serves empty lists for an event with no profile and no crew', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();

    $this->getJson('/api/entrance/delta', entranceTestHeaders($lane['token']))
        ->assertOk()
        ->assertJsonPath('door_checks', [])
        ->assertJsonPath('crew', []);
});

it('serves the ids of the event\'s live crew tickets, so an offline door can tell crew from a guest', function (): void {
    $brand = $this->withBrand();
    $lane = entranceTestLane();
    $issue = app(IssueCrewAdmission::class);
    $kim = $issue->handle($lane['eventId'], $brand->getKey(), ticketPerson(['display_name' => 'Kim Kraft'])->id, 'crew');
    $gone = $issue->handle($lane['eventId'], $brand->getKey(), ticketPerson(['display_name' => 'Gus Gone'])->id, 'crew');
    $gone->forceFill(['state' => 'revoked'])->save();
    $issue->handle((string) Str::ulid(), $brand->getKey(), ticketPerson(['display_name' => 'Mo Elsewhere'])->id, 'crew');
    $guest = Admission::factory()->assigned()->create(['event_id' => $lane['eventId']]);

    $this->getJson('/api/entrance/delta', entranceTestHeaders($lane['token']))
        ->assertOk()
        ->assertJsonPath('crew_admissions', [$kim->id])
        ->assertJsonMissing([$guest->id]);
});
