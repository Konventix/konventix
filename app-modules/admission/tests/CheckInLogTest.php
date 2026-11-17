<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceEventProfile;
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
    $holder = ticketPerson(['display_name' => 'Erika Musterfrau', 'username' => 'erika-m']);
    $admission = Admission::factory()->create(['event_id' => $event['eventId'], 'holder_user_id' => $holder->id]);
    $profile = EntranceEventProfile::withoutBrandScope()->where('event_id', $event['eventId'])->sole();
    $profile->door_checks = [['key' => 'wristband', 'label' => 'Wristband handed out', 'scope' => 'first_entry']];
    $profile->save();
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
            // #788
            ->where('rows.data.2.holderUsername', 'erika-m')
            ->where('rows.data.2.ticketReference', TicketReference::of($f['admission']->id))
            ->where('rows.data.2.deviceLabel', 'Gate A tablet')
            ->where('rows.data.2.nameTag', 'Kim')
            ->where('rows.data.2.answers.0', ['key' => 'wristband', 'outcome' => 'confirmed', 'source' => 'event', 'label' => 'Wristband handed out'])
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
            ->where('rows.data.2.answers.0', ['key' => 'gone-check', 'outcome' => 'refused', 'source' => 'type', 'label' => null]));
});

it('labels a ticket-type answer from the ticket\'s conditions and an event answer from the event checks', function (): void {
    $f = checkInLogFixture($this->withBrand());
    $f['admission']->forceFill(['entry_conditions' => [
        ['key' => 'student', 'label' => 'Student ID', 'verification' => 'visual', 'document_hint' => null],
    ]])->save();
    $f['accepted']->forceFill(['conditions_checked' => [
        ['key' => 'student', 'outcome' => 'confirmed'],
        ['key' => 'wristband', 'outcome' => 'refused', 'source' => 'event'],
        // Same key, other source: the event list has no "student", so it reads as removed.
        ['key' => 'student', 'outcome' => 'confirmed', 'source' => 'event'],
    ]])->save();

    $this->actingAs($f['admin'])
        ->get(entranceConsoleUrl($f['operator'], $f['event']['eventId'], 'log'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('rows.data.2.answers.0.label', 'Student ID')
            ->where('rows.data.2.answers.1.label', 'Wristband handed out')
            ->where('rows.data.2.answers.2.label', null));
});

it('keeps the filters in the page links', function (): void {
    $f = checkInLogFixture($this->withBrand());
    // Derivation: gate A holds 2 rows (10:00, 10:10), so per_page=1 leaves a next page.
    $gateA = $f['laneA']['checkpoint']->id;

    $this->actingAs($f['admin'])
        ->get(entranceConsoleUrl($f['operator'], $f['event']['eventId'], 'log').'?'.http_build_query(['per_page' => 1, 'checkpoint' => $gateA]))
        ->assertInertia(fn (Assert $page) => $page->where('rows.next_page_url', fn ($url) => str_contains((string) $url, 'checkpoint='.$gateA) && str_contains((string) $url, 'per_page=1')));
});

it('shows a console row with its user, and a scan whose token matched no ticket', function (): void {
    $f = checkInLogFixture($this->withBrand());
    $desk = Checkpoint::factory()->forEvent($f['event']['eventId'])->create(['kind' => 'console']);
    $clerk = ticketPerson(['display_name' => 'Desk Clerk']);
    $console = CheckIn::factory()->create([
        'admission_id' => $f['admission']->id, 'registration_id' => $f['admission']->registration_id,
        'checkpoint_id' => $desk->id, 'device_id' => null, 'actor_user_id' => $clerk->id,
        'direction' => 'in', 'scanned_at' => CarbonImmutable::parse('2026-10-16T10:30:00+00:00'),
    ]);
    $orphan = CheckIn::factory()->create([
        'admission_id' => null, 'registration_id' => null,
        'checkpoint_id' => $f['laneA']['checkpoint']->id, 'device_id' => $f['laneA']['device']->id,
        'direction' => 'in', 'scanned_at' => CarbonImmutable::parse('2026-10-16T10:40:00+00:00'),
        'result' => CheckInResult::Rejected, 'reason_code' => 'unknown_admission',
    ]);

    // Derivation: 10:40 orphan is newest, then the 10:30 console row.
    $this->actingAs($f['admin'])
        ->get(entranceConsoleUrl($f['operator'], $f['event']['eventId'], 'log'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 5)
            ->where('rows.data.0.id', $orphan->id)
            ->where('rows.data.0.ticketReference', null)
            ->where('rows.data.0.holderName', null)
            ->where('rows.data.1.id', $console->id)
            ->where('rows.data.1.source', 'console')
            ->where('rows.data.1.consoleUserName', 'Desk Clerk')
            ->where('rows.data.1.deviceLabel', null));
});

it('ignores a checkpoint filter naming another event\'s checkpoint', function (): void {
    $f = checkInLogFixture($this->withBrand());
    $other = attendeeFixture($f['brand'], 'Other Fest');
    $foreign = entranceTestLane($other['eventId']);

    $this->actingAs($f['admin'])
        ->get(entranceConsoleUrl($f['operator'], $f['event']['eventId'], 'log').'?'.http_build_query(['checkpoint' => $foreign['checkpoint']->id]))
        ->assertInertia(fn (Assert $page) => $page->where('rows.total', 3)->where('filters.checkpoint', null));
});

it('includes the whole minute of `to` and refuses out-of-range times', function (): void {
    $f = checkInLogFixture($this->withBrand());
    $f['rejected']->forceFill(['scanned_at' => CarbonImmutable::parse('2026-10-16T10:08:30+00:00')])->save();
    $url = entranceConsoleUrl($f['operator'], $f['event']['eventId'], 'log');

    // Berlin is UTC+2: to=12:08 local covers up to 10:08:59Z, so the 10:08:30Z row is in; the 10:10 row is not.
    $this->actingAs($f['admin'])
        ->get($url.'?'.http_build_query(['from' => '2026-10-16T12:08', 'to' => '2026-10-16T12:08']))
        ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('rows.data.0.id', $f['rejected']->id));

    // Overflowing values are ignored, not rolled over into another date.
    $this->actingAs($f['admin'])
        ->get($url.'?'.http_build_query(['from' => '2026-13-45T99:99']))
        ->assertInertia(fn (Assert $page) => $page->where('rows.total', 3)->where('filters.from', null));
});
