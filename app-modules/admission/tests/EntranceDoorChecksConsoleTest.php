<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Platform\Models\Operator;

/**
 * The console "Door checks" tab (#328, spec §4.4, D-ENT-05): the event-wide
 * check list, saved as a whole. Capability first (403), then operator (404).
 */
function doorChecksProfile(string $eventId): ?EntranceEventProfile
{
    return EntranceEventProfile::withoutBrandScope()->where('event_id', $eventId)->first();
}

it('saves a new list, minting a key for each check and keeping the order', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)
        ->from(entranceConsoleUrl($operator, $event['eventId'], 'door-checks'))
        ->put(entranceConsoleUrl($operator, $event['eventId'], 'door-checks'), ['checks' => [
            ['key' => null, 'label' => 'Wristband handed out', 'scope' => 'first_entry'],
            ['key' => null, 'label' => 'Bag check', 'scope' => 'every_entry'],
        ]])
        ->assertSessionHasNoErrors()
        ->assertRedirect(entranceConsoleUrl($operator, $event['eventId'], 'door-checks'));

    $checks = doorChecksProfile($event['eventId'])->eventDoorChecks();

    // Derivation: two checks went in, so two come out in the same order, each
    // with a fresh 26-character lower-case ULID key (HasUlids' own spelling).
    expect($checks)->toHaveCount(2)
        ->and([$checks[0]['label'], $checks[0]['scope']])->toBe(['Wristband handed out', 'first_entry'])
        ->and([$checks[1]['label'], $checks[1]['scope']])->toBe(['Bag check', 'every_entry'])
        ->and($checks[0]['key'])->toMatch('/^[0-9a-z]{26}$/')
        ->and($checks[1]['key'])->not->toBe($checks[0]['key']);
});

it('creates the profile when the event has none yet, leaving its defaults alone', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);
    [$operator, $admin] = entranceConsole($brand);

    expect(doorChecksProfile($eventId))->toBeNull();

    $this->actingAs($admin)
        ->put(entranceConsoleUrl($operator, $eventId, 'door-checks'), ['checks' => [['key' => null, 'label' => 'Deposit taken', 'scope' => 'first_entry']]])
        ->assertSessionHasNoErrors();

    $profile = doorChecksProfile($eventId);
    expect($profile)->not->toBeNull()
        ->and($profile->eventDoorChecks())->toHaveCount(1)
        ->and($profile->fresh()->reentry_policy->value)->toBe('unlimited');
});

it('keeps the key of a retained check through a rename, reorder and removal', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $event['eventId'], 'door-checks');

    $this->actingAs($admin)->put($url, ['checks' => [
        ['key' => null, 'label' => 'Wristband', 'scope' => 'first_entry'],
        ['key' => null, 'label' => 'Bag check', 'scope' => 'every_entry'],
        ['key' => null, 'label' => 'Deposit', 'scope' => 'first_entry'],
    ]])->assertSessionHasNoErrors();

    [$wristband, $bag, $deposit] = doorChecksProfile($event['eventId'])->eventDoorChecks();
    $this->app->forgetScopedInstances();

    // Rename the wristband, put it last, drop the bag check, add a new one.
    $this->actingAs($admin)->put($url, ['checks' => [
        ['key' => $deposit['key'], 'label' => 'Deposit', 'scope' => 'first_entry'],
        ['key' => $wristband['key'], 'label' => 'Wristband (green)', 'scope' => 'first_entry'],
        ['key' => null, 'label' => 'ID shown', 'scope' => 'every_entry'],
    ]])->assertSessionHasNoErrors();

    $after = doorChecksProfile($event['eventId'])->eventDoorChecks();

    // Derivation: keys travel with their checks (deposit first, renamed
    // wristband second); the bag check's key is gone; the new one has a new key.
    expect(array_column($after, 'key'))->toHaveCount(3)
        ->and($after[0]['key'])->toBe($deposit['key'])
        ->and($after[1]['key'])->toBe($wristband['key'])
        ->and($after[1]['label'])->toBe('Wristband (green)')
        ->and(array_column($after, 'key'))->not->toContain($bag['key'])
        ->and($after[2]['label'])->toBe('ID shown');
});

it('refuses a key the list does not hold, a repeated key, more than ten checks, a long label and a bad scope', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $event['eventId'], 'door-checks');
    $ulid = strtolower((string) Str::ulid());

    // A key nobody minted, e.g. a check another admin deleted meanwhile.
    $this->actingAs($admin)->put($url, ['checks' => [['key' => $ulid, 'label' => 'Ghost', 'scope' => 'first_entry']]])
        ->assertSessionHasErrors(['checks.0.key']);

    $eleven = array_fill(0, 11, ['key' => null, 'label' => 'Check', 'scope' => 'first_entry']);
    $this->actingAs($admin)->put($url, ['checks' => $eleven])->assertSessionHasErrors(['checks']);

    $this->actingAs($admin)->put($url, ['checks' => [['key' => null, 'label' => str_repeat('a', 61), 'scope' => 'first_entry']]])
        ->assertSessionHasErrors(['checks.0.label']);
    $this->actingAs($admin)->put($url, ['checks' => [['key' => null, 'label' => 'Ok', 'scope' => 'weekly']]])
        ->assertSessionHasErrors(['checks.0.scope']);
    $this->actingAs($admin)->put($url, ['checks' => [['key' => null, 'label' => '', 'scope' => 'first_entry']]])
        ->assertSessionHasErrors(['checks.0.label']);

    // Nothing was written by any of the refusals.
    expect(doorChecksProfile($event['eventId'])->eventDoorChecks())->toBe([]);

    $this->actingAs($admin)->put($url, ['checks' => [['key' => null, 'label' => 'One', 'scope' => 'first_entry']]])->assertSessionHasNoErrors();
    $key = doorChecksProfile($event['eventId'])->eventDoorChecks()[0]['key'];

    $this->actingAs($admin)->put($url, ['checks' => [
        ['key' => $key, 'label' => 'One', 'scope' => 'first_entry'],
        ['key' => $key, 'label' => 'One again', 'scope' => 'first_entry'],
    ]])->assertSessionHasErrors(['checks.1.key']);
});

it('can empty the list', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $event['eventId'], 'door-checks');

    $this->actingAs($admin)->put($url, ['checks' => [['key' => null, 'label' => 'One', 'scope' => 'first_entry']]])->assertSessionHasNoErrors();
    $this->actingAs($admin)->put($url, ['checks' => []])->assertSessionHasNoErrors();

    expect(doorChecksProfile($event['eventId'])->eventDoorChecks())->toBe([]);
});

it('is 403 without admission.manage-checkpoints, for the page and the save', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.check-in-attendees']); // check-in-attendees only

    $this->actingAs($admin)->get(entranceConsoleUrl($operator, $event['eventId'], 'door-checks'))->assertForbidden();
    $this->actingAs($admin)->put(entranceConsoleUrl($operator, $event['eventId'], 'door-checks'), ['checks' => []])->assertForbidden();
});

it('is 404 for another operator\'s event, even holding the capability', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $stranger = Operator::factory()->create();
    [$strangerOperator, $strangerAdmin] = entranceConsole($brand, operator: $stranger, host: 'admin.elsewhere.test');

    $this->actingAs($strangerAdmin)->get(entranceConsoleUrl($strangerOperator, $event['eventId'], 'door-checks'))->assertNotFound();
    $this->actingAs($strangerAdmin)->put(entranceConsoleUrl($strangerOperator, $event['eventId'], 'door-checks'), ['checks' => []])->assertNotFound();
});

it('renders the tab with the stored checks and the limits', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    $profile = doorChecksProfile($event['eventId']);
    $profile->door_checks = [['key' => '01j0000000000000000wristb1', 'label' => 'Wristband handed out', 'scope' => 'first_entry']];
    $profile->save();
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $event['eventId'], 'door-checks'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/entrance/DoorChecks')
            ->where('event.id', $event['eventId'])
            ->where('tabs.current', 'door-checks')
            ->where('checks', [['key' => '01j0000000000000000wristb1', 'label' => 'Wristband handed out', 'scope' => 'first_entry']])
            ->where('limits', ['max' => 10, 'labelMax' => 60]));
});
