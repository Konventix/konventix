<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Models\BadgeRule;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;

/**
 * The Label stations tab (#655): list with job counts, enrol with the token
 * shown once, revoke, "Print test label", and the ticket page's reprint.
 * Every brand-owned row exists before the first admin-host request
 * (.ai/rules/tests.md).
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

it('lists the event\'s stations with status and job counts, and not other events\' ones', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create(['name' => 'North gate']);
    $active = LabelStation::factory()->create(['event_id' => $eventId, 'label' => 'Active one', 'checkpoint_id' => $door->id, 'expires_at' => now()->addDay()]);
    LabelStation::factory()->revoked()->create(['event_id' => $eventId, 'label' => 'Revoked one']);
    LabelStation::factory()->expiresAt(now()->subMinute())->create(['event_id' => $eventId, 'label' => 'Expired one']);
    LabelStation::factory()->create(['label' => 'Other event']);
    LabelJob::factory()->count(2)->create(['label_station_id' => $active->id, 'event_id' => $eventId, 'created_at' => now()->subMinutes(5)]);
    LabelJob::factory()->create(['label_station_id' => $active->id, 'event_id' => $eventId, 'status' => LabelJobStatus::Failed, 'failure_reason' => 'Out of labels', 'failed_at' => now()]);
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $eventId, 'label-stations'))
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $rows = collect($page->toArray()['props']['stations'])->keyBy('label');

            expect($rows->keys()->sort()->values()->all())->toBe(['Active one', 'Expired one', 'Revoked one'])
                ->and($rows['Active one']['status'])->toBe('active')
                ->and($rows['Revoked one']['status'])->toBe('revoked')
                ->and($rows['Expired one']['status'])->toBe('expired')
                ->and($rows['Active one']['checkpointName'])->toBe('North gate')
                ->and($rows['Active one']['openJobs'])->toBe(2)
                ->and($rows['Active one']['failedJobs'])->toBe(1)
                ->and($rows['Active one']['lastFailure'])->toBe('Out of labels');
        })
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/entrance/LabelStations')
            ->where('tabs.current', 'label-stations')
            ->where('issued', null));
});

it('enrols a station and shows its token once, stored only as a hash', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, 'label-stations');

    $this->actingAs($admin)
        ->post($url, ['label' => 'Einlass Nord', 'checkpointId' => $door->id, 'rotate' => 90, 'expiresAt' => '2026-10-17T06:00:00+00:00'])
        ->assertSessionHasNoErrors()
        ->assertRedirect($url);

    $station = LabelStation::withoutBrandScope()->sole();
    $token = null;

    $this->actingAs($admin)->get($url)->assertInertia(function (Assert $page) use ($station, &$token): void {
        $issued = $page->toArray()['props']['issued'];
        $token = $issued['token'];

        expect($issued['stationId'])->toBe($station->id)
            ->and($token)->toStartWith('kls_')
            ->and(LabelStation::hashToken($token))->toBe($station->token_hash);
    });

    $this->app->forgetScopedInstances();
    $this->actingAs($admin)->get($url)->assertInertia(fn (Assert $page) => $page->where('issued', null));

    // The station authenticates with the token it was just shown.
    $this->getJson('/api/label-station/ping', labelStationHeaders($token))->assertOk()->assertJsonPath('station.label', 'Einlass Nord');
    expect($station->fresh()->checkpoint_id)->toBe($door->id)
        ->and($station->fresh()->created_by_user_id)->toBe($admin->id);
});

it('refuses a past expiry, a bad rotation and another event\'s checkpoint', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $elsewhere = Checkpoint::factory()->forEvent((string) Str::ulid())->create();
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, 'label-stations');

    $this->actingAs($admin)->post($url, ['label' => 'S', 'rotate' => 90, 'expiresAt' => '2026-10-16T17:00:00+00:00'])->assertSessionHasErrors('expiresAt');
    $this->actingAs($admin)->post($url, ['label' => 'S', 'rotate' => 45, 'expiresAt' => '2026-10-17T06:00:00+00:00'])->assertSessionHasErrors('rotate');
    $this->actingAs($admin)->post($url, ['label' => 'S', 'rotate' => 90, 'checkpointId' => $elsewhere->id, 'expiresAt' => '2026-10-17T06:00:00+00:00'])->assertSessionHasErrors('checkpointId');

    expect(LabelStation::withoutBrandScope()->count())->toBe(0);
});

it('revokes a station and answers 404 for another event\'s', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    ['eventId' => $otherId] = attendeeFixture($brand);
    $mine = LabelStation::factory()->create(['event_id' => $eventId]);
    $theirs = LabelStation::factory()->create(['event_id' => $otherId]);
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)->post(entranceConsoleUrl($operator, $eventId, "label-stations/{$theirs->id}/revoke"))->assertNotFound();
    $this->actingAs($admin)->post(entranceConsoleUrl($operator, $eventId, "label-stations/{$mine->id}/revoke"))->assertRedirect();

    expect($mine->fresh()->isRevoked())->toBeTrue()->and($theirs->fresh()->isRevoked())->toBeFalse();
});

it('switches printing on check-in per station and answers 404 for another event\'s', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    ['eventId' => $otherId] = attendeeFixture($brand);
    $mine = LabelStation::factory()->create(['event_id' => $eventId]);
    $theirs = LabelStation::factory()->create(['event_id' => $otherId]);
    [$operator, $admin] = entranceConsole($brand);

    expect($mine->print_on_check_in)->toBeTrue();

    $this->actingAs($admin)->post(entranceConsoleUrl($operator, $eventId, "label-stations/{$theirs->id}/print-on-check-in"), ['enabled' => false])->assertNotFound();
    $this->actingAs($admin)->post(entranceConsoleUrl($operator, $eventId, "label-stations/{$mine->id}/print-on-check-in"), ['enabled' => false])->assertRedirect();

    expect($mine->fresh()->print_on_check_in)->toBeFalse()
        ->and($theirs->fresh()->print_on_check_in)->toBeTrue();

    $this->actingAs($admin)->post(entranceConsoleUrl($operator, $eventId, "label-stations/{$mine->id}/print-on-check-in"), ['enabled' => true])->assertRedirect();

    expect($mine->fresh()->print_on_check_in)->toBeTrue();
});

it('queues a test label for a station', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $station = LabelStation::factory()->create(['event_id' => $eventId]);
    $revoked = LabelStation::factory()->revoked()->create(['event_id' => $eventId]);
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)->post(entranceConsoleUrl($operator, $eventId, "label-stations/{$station->id}/test-label"))->assertRedirect();
    $this->actingAs($admin)->post(entranceConsoleUrl($operator, $eventId, "label-stations/{$revoked->id}/test-label"))->assertSessionHasErrors('stationId');

    $job = LabelJob::withoutBrandScope()->sole();
    expect($job->kind)->toBe(LabelJobKind::Test)
        ->and($job->label_station_id)->toBe($station->id)
        ->and($job->admission_id)->toBeNull()
        ->and($job->requested_by_user_id)->toBe($admin->id);
});

it('needs manage-checkpoints for the tab', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.print-badge']);

    $this->actingAs($admin)->get(entranceConsoleUrl($operator, $eventId, 'label-stations'))->assertForbidden();
    $this->actingAs($admin)->post(entranceConsoleUrl($operator, $eventId, 'label-stations'), ['label' => 'S', 'rotate' => 90, 'expiresAt' => '2026-10-17T06:00:00+00:00'])->assertForbidden();
});

it('reprints a ticket\'s label at a chosen station of its event', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $ticket = attendeeTicket($brand, $eventId);
    $station = LabelStation::factory()->create(['event_id' => $eventId]);
    $revoked = LabelStation::factory()->revoked()->create(['event_id' => $eventId]);
    $foreign = LabelStation::factory()->create();
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.print-badge', 'admission.check-in-attendees']);
    $url = attendeeTicketUrl($operator, $ticket->id, 'label-reprint');

    $this->actingAs($admin)->get(attendeeTicketUrl($operator, $ticket->id))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('ticket.labelStations', 1)
        ->where('ticket.labelStations.0.id', $station->id));

    $this->actingAs($admin)->post($url, ['stationId' => $foreign->id])->assertNotFound();
    $this->actingAs($admin)->post($url, ['stationId' => $revoked->id])->assertNotFound();
    $this->actingAs($admin)->post($url, ['stationId' => $station->id])->assertRedirect();

    $job = LabelJob::withoutBrandScope()->sole();
    expect($job->kind)->toBe(LabelJobKind::Reprint)
        ->and($job->admission_id)->toBe($ticket->id)
        ->and($job->label_station_id)->toBe($station->id);
});

it('refuses a reprint without print-badge', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $ticket = attendeeTicket($brand, $eventId);
    $station = LabelStation::factory()->create(['event_id' => $eventId]);
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.check-in-attendees']);

    $this->actingAs($admin)->post(attendeeTicketUrl($operator, $ticket->id, 'label-reprint'), ['stationId' => $station->id])->assertForbidden();
    expect(LabelJob::withoutBrandScope()->count())->toBe(0);
});

it('offers the event\'s usable label stations on the attendee list, and none without print-badge', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $station = LabelStation::factory()->create(['event_id' => $eventId, 'label' => 'Einlass Nord']);
    LabelStation::factory()->revoked()->create(['event_id' => $eventId]);
    LabelStation::factory()->create();

    [$operator, $admin] = attendeeConsoleOperator($brand, ['platform.access-admin', 'admission.check-in-attendees', 'admission.print-badge']);

    $this->actingAs($admin)->get(attendeeListUrl($operator, $eventId))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('canPrintBadge', true)
        ->has('labelStations', 1)
        ->where('labelStations.0.id', $station->id)
        ->where('labelStations.0.label', 'Einlass Nord'));

    $this->app->forgetScopedInstances();
    [$operator, $viewer] = attendeeConsoleOperator($brand, ['platform.access-admin', 'admission.check-in-attendees']);

    $this->actingAs($viewer)->get(attendeeListUrl($operator, $eventId))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('canPrintBadge', false)
        ->where('labelStations', []));
});

it('sends the operator back to the attendee list after a reprint from there', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $ticket = attendeeTicket($brand, $eventId);
    $station = LabelStation::factory()->create(['event_id' => $eventId]);
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.print-badge', 'admission.check-in-attendees']);
    $list = attendeeListUrl($operator, $eventId);

    $this->actingAs($admin)->from($list)->post(attendeeTicketUrl($operator, $ticket->id, 'label-reprint'), ['stationId' => $station->id])->assertRedirect($list);
    expect(LabelJob::withoutBrandScope()->where('label_station_id', $station->id)->count())->toBe(1);
});

it('warns on the label stations tab only when the rules give no ticket of the event a label', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, 'label-stations');

    // Nothing set: as before the rules, every holder gets a label.
    $this->actingAs($admin)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('tabs.notice', null));

    $rule = new BadgeRule(['rule_key' => 'brand', 'scope' => 'brand', 'label_enabled' => false]);
    $rule->forceFill(['brand_id' => $brand->getKey()])->save();

    $this->actingAs($admin)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('tabs.notice', fn (string $notice): bool => str_contains($notice, 'print nothing')));
});
