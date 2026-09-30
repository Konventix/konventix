<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Support\TicketReference;
use Konventix\Platform\Models\Brand;

/**
 * The console's check-in log (entrance PWA design §4.5): every row of the
 * event, newest first, with the filters of the spec, behind
 * `admission.view-check-in-log`. Frozen at 2026-10-16 18:00 UTC.
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

/** Three rows on two checkpoints of one event: 10:00 (accepted), 10:05 (rejected), 10:10 (accepted, undone). */
function checkInLogFixture(Brand $brand): array
{
    $event = attendeeFixture($brand);
    $holder = ticketPerson(['display_name' => 'Erika Musterfrau']);
    $admission = Admission::factory()->create(['event_id' => $event['eventId'], 'holder_user_id' => $holder->id]);
    $laneA = entranceTestLane($event['eventId']);
    $laneB = entranceTestLane($event['eventId']);
    $laneA['device']->forceFill(['label' => 'Gate A tablet'])->save();

    $accepted = cancelTestCheckIn($laneA, $admission, '2026-10-16T10:00:00+00:00', 'in', [
        'operator_label' => 'Kim',
        'conditions_checked' => [['key' => 'wristband', 'outcome' => 'confirmed', 'source' => 'event']],
    ]);
    $rejected = cancelTestCheckIn($laneB, $admission, '2026-10-16T10:05:00+00:00', 'in', [
        'result' => CheckInResult::Rejected, 'reason_code' => 'reentry_not_permitted',
    ]);
    $undone = cancelTestCheckIn($laneA, $admission, '2026-10-16T10:10:00+00:00', 'in', [
        'cancelled_at' => CarbonImmutable::parse('2026-10-16T10:11:00+00:00'),
        'cancelled_by_device_id' => $laneA['device']->id,
        'cancelled_by_operator_label' => 'Kim',
        'client_cancel_id' => 'c1',
    ]);

    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.view-check-in-log']);

    return compact('brand', 'event', 'admission', 'laneA', 'laneB', 'accepted', 'rejected', 'undone', 'operator', 'admin');
}

it('lists every row of the event, newest first, with names, device, name tag, answers and the cancelled marker', function (): void {
    $f = checkInLogFixture($this->withBrand());

    $this->actingAs($f['admin'])
        ->get(entranceConsoleUrl($f['operator'], $f['event']['eventId'], 'log'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/entrance/Log')
            // Derivation: 3 rows seeded for the event.
            ->where('rows.total', 3)
            ->where('rows.data.0.id', $f['undone']->id)
            ->where('rows.data.1.id', $f['rejected']->id)
            ->where('rows.data.2.id', $f['accepted']->id)
            ->where('rows.data.2.holderName', 'Erika Musterfrau')
            ->where('rows.data.2.ticketReference', TicketReference::of($f['admission']->id))
            ->where('rows.data.2.deviceLabel', 'Gate A tablet')
            ->where('rows.data.2.nameTag', 'Kim')
            ->where('rows.data.2.answers.0', ['key' => 'wristband', 'outcome' => 'confirmed', 'source' => 'event'])
            ->where('rows.data.1.result', 'rejected')
            ->where('rows.data.1.reason', fn ($reason) => is_string($reason) && $reason !== '')
            ->where('rows.data.0.cancelledByDeviceLabel', 'Gate A tablet')
            ->where('rows.data.0.cancelledByNameTag', 'Kim')
            ->where('rows.data.2.cancelledAt', null)
            ->where('timezone', 'Europe/Berlin')
            ->has('checkpoints', 2));
});

it('filters by result', function (string $filter, array $expectedIds): void {
    $f = checkInLogFixture($this->withBrand());
    $ids = ['accepted' => $f['accepted']->id, 'rejected' => $f['rejected']->id, 'undone' => $f['undone']->id];

    $this->actingAs($f['admin'])
        ->get(entranceConsoleUrl($f['operator'], $f['event']['eventId'], 'log').'?'.http_build_query(['result' => $filter]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', count($expectedIds))
            ->where('rows.data', fn ($rows) => collect($rows)->pluck('id')->all() === array_map(fn (string $k): string => $ids[$k], $expectedIds)));
})->with([
    'rejected only' => ['rejected', ['rejected']],
    'cancelled only' => ['cancelled', ['undone']],
    'unknown value means all' => ['bogus', ['undone', 'rejected', 'accepted']],
]);

it('filters by checkpoint', function (): void {
    $f = checkInLogFixture($this->withBrand());

    $this->actingAs($f['admin'])
        ->get(entranceConsoleUrl($f['operator'], $f['event']['eventId'], 'log').'?'.http_build_query(['checkpoint' => $f['laneB']['checkpoint']->id]))
        ->assertInertia(fn (Assert $page) => $page
            // Derivation: only the 10:05 row was written at gate B.
            ->where('rows.total', 1)->where('rows.data.0.id', $f['rejected']->id));
});

it('reads the time range in the event\'s timezone', function (): void {
    $f = checkInLogFixture($this->withBrand());

    // Europe/Berlin is UTC+2 on 2026-10-16: 12:03 local = 10:03Z, 12:08 local = 10:08Z => only the 10:05Z row.
    $this->actingAs($f['admin'])
        ->get(entranceConsoleUrl($f['operator'], $f['event']['eventId'], 'log').'?'.http_build_query(['from' => '2026-10-16T12:03', 'to' => '2026-10-16T12:08']))
        ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('rows.data.0.id', $f['rejected']->id));

    // Nonsense is ignored rather than an error.
    $this->actingAs($f['admin'])
        ->get(entranceConsoleUrl($f['operator'], $f['event']['eventId'], 'log').'?'.http_build_query(['from' => 'yesterday-ish']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('rows.total', 3));
});

it('paginates', function (): void {
    $f = checkInLogFixture($this->withBrand());

    $this->actingAs($f['admin'])
        ->get(entranceConsoleUrl($f['operator'], $f['event']['eventId'], 'log').'?'.http_build_query(['per_page' => 2]))
        ->assertInertia(fn (Assert $page) => $page->where('rows.total', 3)->has('rows.data', 2)->where('rows.last_page', 2));
});

it('does not show another event\'s rows', function (): void {
    $f = checkInLogFixture($this->withBrand());
    $other = attendeeFixture($f['brand'], 'Other Fest');
    $otherLane = entranceTestLane($other['eventId']);
    $otherAdmission = Admission::factory()->create(['event_id' => $other['eventId']]);
    cancelTestCheckIn($otherLane, $otherAdmission, '2026-10-16T10:20:00+00:00');

    $this->actingAs($f['admin'])
        ->get(entranceConsoleUrl($f['operator'], $f['event']['eventId'], 'log'))
        ->assertInertia(fn (Assert $page) => $page->where('rows.total', 3));
});

it('is 403 without admission.view-check-in-log and 404 for another operator\'s event', function (): void {
    $f = checkInLogFixture($this->withBrand());
    [$operator, $nobody] = entranceConsole($f['brand'], ['platform.access-admin'], host: 'admin.log-nobody.test');

    $this->actingAs($nobody)->get(entranceConsoleUrl($operator, $f['event']['eventId'], 'log'))->assertForbidden();

    $foreignBrand = ticketOperatorBrand();
    $this->withBrand($foreignBrand);
    $foreignEvent = attendeeFixture($foreignBrand, 'Foreign Fest');
    $this->withBrand($f['brand']);
    $this->actingAs($f['admin'])->get(entranceConsoleUrl($f['operator'], $foreignEvent['eventId'], 'log'))->assertNotFound();
});

it('sends an account that may only read the log straight to this tab', function (): void {
    $brand = $this->withBrand();
    $event = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand, ['platform.access-admin', 'admission.view-check-in-log']);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $event['eventId']))
        ->assertRedirect(entranceConsoleUrl($operator, $event['eventId'], 'log'));
});

it('still lists an answer whose check has since been removed', function (): void {
    $f = checkInLogFixture($this->withBrand());
    $f['accepted']->forceFill(['conditions_checked' => [
        ['key' => 'gone-check', 'outcome' => 'refused'],
    ]])->save();

    // Derivation: a legacy answer (no source) and a key no check list holds any more still come through, source defaulting to type.
    $this->actingAs($f['admin'])
        ->get(entranceConsoleUrl($f['operator'], $f['event']['eventId'], 'log'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('rows.data.2.answers.0', ['key' => 'gone-check', 'outcome' => 'refused', 'source' => 'type']));
});
