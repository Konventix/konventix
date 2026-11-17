<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Messaging\Actions\SaveOnCallPattern;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\OnCallOverride;
use Konventix\Messaging\Models\OnCallSlot;
use Konventix\Messaging\Queries\OnCallRosterQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Operators\OperatorContext;

/*
 * Notifications → On call (#649 AP6, D-NTF-10/-11): the weekly grid, the
 * exceptions, the "on call now" card and the gap warning, all behind
 * `messaging.manage-notice-chains` and audited.
 */

beforeEach(function (): void {
    messagingNoticeFixtures();
    $this->operator = Operator::factory()->create();
    $this->operator->forceFill(['admin_host' => 'admin.oncalladmin.test'])->save();
    app(OperatorContext::class)->set($this->operator);
    $this->brand = Brand::factory()->for($this->operator)->create(['name' => 'Sxlan']);
    messagingNoticeTimezone($this->brand->id, 'Europe/Berlin');
    $this->url = 'http://admin.oncalladmin.test/admin/notifications/on-call';
    $this->manager = messagingNoticeHolder($this->operator->getKey(), ['platform.access-admin', Permission::ManageNoticeChains->value], 'Chain Manager');
    $this->a = messagingNoticeDesk($this->brand->id, 'Desk A');
    $this->b = messagingNoticeDesk($this->brand->id, 'Desk B');
});

it('answers 403 without the permission, on every route', function (): void {
    $plain = messagingNoticeHolder($this->operator->getKey(), ['platform.access-admin'], 'Plain console');
    $override = onCallOverride($this->operator->getKey(), '2030-01-01 00:00:00', '2030-01-02 00:00:00', null);

    $this->actingAs($plain)->get($this->url)->assertForbidden();
    $this->actingAs($plain)->putJson($this->url.'/pattern', ['slots' => []])->assertForbidden();
    $this->actingAs($plain)->postJson($this->url.'/overrides', ['startsAt' => '2030-01-01T00:00', 'endsAt' => '2030-01-02T00:00', 'userIds' => []])->assertForbidden();
    $this->actingAs($plain)->deleteJson($this->url.'/overrides/'.$override->id)->assertForbidden();
    expect(OnCallOverride::query()->count())->toBe(1);
});

it('logs the refusal', function (): void {
    Log::spy();
    $plain = messagingNoticeHolder($this->operator->getKey(), ['platform.access-admin'], 'Plain console');

    $this->actingAs($plain)->putJson($this->url.'/pattern', ['slots' => []])->assertForbidden();

    assertAuthorizationDeniedLogged(OnCallRosterQuery::class);
});

it('renders the page with the zone, the grouped slots, the exceptions, who is on call now and the gaps', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-14 12:00:00', 'UTC')); // Wednesday 14:00 Berlin
    $operatorId = $this->operator->getKey();
    onCallStore($operatorId, 3, '13:00:00', '15:00:00', $this->a->id);
    onCallStore($operatorId, 3, '13:00:00', '15:00:00', $this->b->id);
    onCallStore($operatorId, 5, '22:00:00', '06:00:00', $this->b->id);
    onCallOverride($operatorId, '2026-10-20 08:00:00', '2026-10-21 08:00:00', null, 'Event weekend');
    onCallOverride($operatorId, '2026-10-01 08:00:00', '2026-10-02 08:00:00', $this->a->id); // over: not listed

    $this->actingAs($this->manager)->get($this->url)->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/notifications/on-call/Index')
        ->where('zone', 'Europe/Berlin')
        ->has('slots', 2)
        ->where('slots.0.weekday', 3)
        ->where('slots.0.startsAt', '13:00')
        ->where('slots.0.endsAt', '15:00')
        ->where('slots.0.members', fn ($members): bool => collect($members)->pluck('id')->sort()->values()->all() === collect([$this->a->id, $this->b->id])->sort()->values()->all())
        ->where('slots.1.endsAt', '06:00')
        ->has('overrides', 1)
        ->where('overrides.0.startsAt', '2026-10-20T10:00:00+02:00')
        ->where('overrides.0.member', null)
        ->where('overrides.0.note', 'Event weekend')
        ->where('overrides.0.active', false)
        ->where('onCall.members', fn ($members): bool => collect($members)->pluck('id')->sort()->values()->all() === collect([$this->a->id, $this->b->id])->sort()->values()->all())
        ->where('onCall.overridden', false)
        ->where('onCall.asOf', '2026-10-14T14:00:00+02:00')
        ->where('gaps.0.startsAt', '2026-10-14T15:00:00+02:00')
        ->has('gaps'));
});

it('warns of no gap when the week is covered round the clock', function (): void {
    foreach ([1, 2, 3, 4, 5, 6, 7] as $weekday) {
        onCallStore($this->operator->getKey(), $weekday, '00:00:00', '00:00:00', $this->a->id);
    }

    $this->actingAs($this->manager)->get($this->url)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('gaps', [])
        ->where('onCall.members.0.id', $this->a->id)
        ->where('onCall.members.0.username', $this->a->username));
});

it('shows an empty plan as a gap with nobody on call', function (): void {
    $this->actingAs($this->manager)->get($this->url)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('slots', [])
        ->where('onCall.members', [])
        ->has('gaps', 1));
});

describe('the weekly pattern', function (): void {
    it('replaces the pattern as a whole, one row per person, and audits it with counts only', function (): void {
        onCallStore($this->operator->getKey(), 1, '08:00:00', '09:00:00', $this->a->id);
        // Another operator's plan is not touched.
        $other = Operator::factory()->create();
        onCallStore($other->getKey(), 1, '08:00:00', '09:00:00', $this->a->id);

        $this->actingAs($this->manager)->put($this->url.'/pattern', ['slots' => [
            ['weekday' => 2, 'startsAt' => '18:00', 'endsAt' => '08:00', 'userIds' => [$this->a->id, $this->b->id]],
            ['weekday' => 6, 'startsAt' => '00:00', 'endsAt' => '00:00', 'userIds' => [$this->b->id]],
        ]])->assertRedirect($this->url);

        $rows = OnCallSlot::query()->where('operator_id', $this->operator->getKey())->orderBy('weekday')->get();

        expect($rows)->toHaveCount(3)
            ->and($rows->pluck('weekday')->all())->toBe([2, 2, 6])
            ->and(substr($rows[0]->starts_at_time, 0, 5))->toBe('18:00')
            ->and(substr($rows[0]->ends_at_time, 0, 5))->toBe('08:00')
            ->and(OnCallSlot::query()->where('operator_id', $other->getKey())->count())->toBe(1);

        $entry = AuditLogEntry::query()->where('action', 'messaging.on-call-pattern.saved')->sole();

        expect($entry->subject_id)->toBe((string) $this->operator->getKey())
            ->and($entry->context)->toBe(['slots' => 2, 'assignments' => 3]);
    });

    it('saves an empty list as an empty pattern', function (): void {
        onCallStore($this->operator->getKey(), 1, '08:00:00', '09:00:00', $this->a->id);

        $this->actingAs($this->manager)->put($this->url.'/pattern', ['slots' => []])->assertRedirect($this->url);

        expect(OnCallSlot::query()->count())->toBe(0);
    });

    it('refuses a bad slot and keeps the previous pattern', function (array $slot, string $errorKey): void {
        onCallStore($this->operator->getKey(), 1, '08:00:00', '09:00:00', $this->a->id);

        $this->actingAs($this->manager)->putJson($this->url.'/pattern', ['slots' => [
            ['weekday' => 2, 'startsAt' => '08:00', 'endsAt' => '12:00', 'userIds' => [$this->a->id], ...$slot],
        ]])->assertUnprocessable()->assertJsonValidationErrors($errorKey);

        expect(OnCallSlot::query()->sole()->weekday)->toBe(1)
            ->and(AuditLogEntry::query()->where('action', 'messaging.on-call-pattern.saved')->count())->toBe(0);
    })->with([
        'weekday 0' => [['weekday' => 0], 'slots.0.weekday'],
        'weekday 8' => [['weekday' => 8], 'slots.0.weekday'],
        'bad time' => [['startsAt' => '25:00'], 'slots.0.startsAt'],
        'seconds' => [['endsAt' => '12:00:30'], 'slots.0.endsAt'],
        'empty slot' => [['endsAt' => '08:00'], 'slots.0.endsAt'],
        'empty slot at 00:00 is the whole day, so 08:00 to 08:00 is the slip' => [['startsAt' => '09:30', 'endsAt' => '09:30'], 'slots.0.endsAt'],
        'nobody' => [['userIds' => []], 'slots.0.userIds'],
        'unknown account' => [['userIds' => ['01arz3ndektsv4rrffq69g5fav']], 'slots.0.userIds'],
        'malformed id' => [['userIds' => ['nope']], 'slots.0.userIds.0'],
    ]);

    it('is refused for another operator when dispatched directly', function (): void {
        $other = Operator::factory()->create();
        messagingConsoleSignIn($this->operator, $this->manager);
        app(OperatorContext::class)->set($this->operator);

        expect(fn () => app(ActionDispatcher::class)->dispatch(SaveOnCallPattern::class, (string) $other->getKey(), []))
            ->toThrow(AuthorizationDenied::class);
    });
});

describe('exceptions', function (): void {
    it('adds an exception typed on the roster’s clock, one row per person, and audits it', function (): void {
        $this->actingAs($this->manager)->post($this->url.'/overrides', [
            'startsAt' => '2026-12-24T18:00', 'endsAt' => '2026-12-27T08:00',
            'userIds' => [$this->a->id, $this->b->id], 'note' => '  Christmas ',
        ])->assertRedirect($this->url);

        $rows = OnCallOverride::query()->orderBy('user_id')->get();

        expect($rows)->toHaveCount(2)
            // Berlin is UTC+1 in December.
            ->and($rows[0]->starts_at->toIso8601String())->toBe('2026-12-24T17:00:00+00:00')
            ->and($rows[0]->ends_at->toIso8601String())->toBe('2026-12-27T07:00:00+00:00')
            ->and($rows[0]->note)->toBe('Christmas');

        $entry = AuditLogEntry::query()->where('action', 'messaging.on-call-override.added')->sole();

        expect($entry->context)->toBe(['starts_at' => '2026-12-24T17:00:00+00:00', 'ends_at' => '2026-12-27T07:00:00+00:00', 'people' => 2]);
    });

    it('adds an exception with nobody as an explicit gap', function (): void {
        $this->actingAs($this->manager)->post($this->url.'/overrides', [
            'startsAt' => '2026-12-24T18:00', 'endsAt' => '2026-12-25T08:00', 'userIds' => [],
        ])->assertRedirect($this->url);

        expect(OnCallOverride::query()->sole()->user_id)->toBeNull();
    });

    it('refuses a bad exception', function (array $payload, string $errorKey): void {
        $this->actingAs($this->manager)->postJson($this->url.'/overrides', [
            'startsAt' => '2026-12-24T18:00', 'endsAt' => '2026-12-25T08:00', 'userIds' => [], ...$payload,
        ])->assertUnprocessable()->assertJsonValidationErrors($errorKey);

        expect(OnCallOverride::query()->count())->toBe(0);
    })->with([
        'end before start' => [['endsAt' => '2026-12-24T17:00'], 'endsAt'],
        'end equals start' => [['endsAt' => '2026-12-24T18:00'], 'endsAt'],
        'longer than a year' => [['endsAt' => '2028-01-01T00:00'], 'endsAt'],
        'not a date' => [['startsAt' => 'tomorrow'], 'startsAt'],
        'unknown account' => [['userIds' => ['01arz3ndektsv4rrffq69g5fav']], 'userIds'],
        'long note' => [['note' => str_repeat('x', 256)], 'note'],
    ]);

    it('removes an exception and audits it, a second removal is a 404', function (): void {
        $override = onCallOverride($this->operator->getKey(), '2030-01-01 00:00:00', '2030-01-02 00:00:00', null);

        $this->actingAs($this->manager)->delete($this->url.'/overrides/'.$override->id)->assertRedirect($this->url);

        expect(OnCallOverride::query()->count())->toBe(0)
            ->and(AuditLogEntry::query()->where('action', 'messaging.on-call-override.removed')->sole()->context['gap'])->toBeTrue();

        $this->actingAs($this->manager)->delete($this->url.'/overrides/'.$override->id)->assertNotFound();
    });

    it('answers 404 for another operator’s exception', function (): void {
        $other = onCallOverride((string) Operator::factory()->create()->getKey(), '2030-01-01 00:00:00', '2030-01-02 00:00:00', null);

        $this->actingAs($this->manager)->delete($this->url.'/overrides/'.$other->id)->assertNotFound();

        expect(OnCallOverride::query()->count())->toBe(1);
    });
});

it('adds an On call entry to the console navigation, shown by the page Query', function (): void {
    $entry = app(NavigationRegistry::class)->all()->first(fn (NavigationItem $item): bool => $item->url === '/admin/notifications/on-call');

    expect($entry)->not->toBeNull()
        ->and($entry->query)->toBe(OnCallRosterQuery::class)
        ->and(OnCallRosterQuery::capability())->toBe(Permission::ManageNoticeChains);
});

it('links to the roster from the chains page', function (): void {
    $source = file_get_contents(base_path('app-modules/messaging/resources/js/pages/admin/notifications/chains/Index.vue'));

    expect($source)->toContain('routes/admin/notifications/on-call');
});

it('moves the roster to the surviving account on a merge and drops what the survivor already holds (#649 AP6)', function (): void {
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $operatorId = (string) Str::ulid();
    $moving = onCallStore($operatorId, 2, '08:00:00', '18:00:00', $closed);
    onCallStore($operatorId, 3, '08:00:00', '18:00:00', $closed);
    onCallStore($operatorId, 3, '08:00:00', '18:00:00', $survivor);
    $swap = onCallOverride($operatorId, '2030-01-01 00:00:00', '2030-01-02 00:00:00', $closed);
    onCallOverride($operatorId, '2030-02-01 00:00:00', '2030-02-02 00:00:00', $closed);
    onCallOverride($operatorId, '2030-02-01 00:00:00', '2030-02-02 00:00:00', $survivor);

    $report = identityMergeDispatch($survivor, $closed);

    expect($moving->refresh()->user_id)->toBe($survivor)
        ->and($swap->refresh()->user_id)->toBe($survivor)
        ->and(OnCallSlot::query()->where('user_id', $closed)->count())->toBe(0)
        ->and(OnCallOverride::query()->where('user_id', $closed)->count())->toBe(0)
        ->and(OnCallSlot::query()->where('user_id', $survivor)->count())->toBe(2)
        ->and(OnCallOverride::query()->where('user_id', $survivor)->count())->toBe(2)
        ->and(collect(identityMergeLines($report, 'messaging'))->pluck('count', 'what')->all())->toBe(['On-call slots' => 1, 'On-call exceptions' => 1]);
});
