<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Queries\EventPlanSeatsQuery;
use Konventix\Resources\Queries\UnplacedClaimsOverviewQuery;
use Konventix\Resources\Queries\UnplacedClaimsQuery;

/**
 * The dashboard's claims-without-a-place overview (#524): one grouped read of
 * the open seat claims of every event whose window has not ended, for the
 * selected brands. "Without a place" is the unplaced page's definition
 * (`UnplacedClaimsQuery`), and the two are pinned to agree. The clock stands
 * at 2026-10-17 12:00 UTC. Helpers are prefixed `unplacedOverview` (Pest
 * helpers are process-global, .ai/rules/tests.md).
 */
function unplacedOverviewEvent(Brand $brand, string $name, string $startsAt, string $endsAt): string
{
    return seatingProjectWindow((string) Str::ulid(), (string) $brand->getKey(), $startsAt, $endsAt, 'UTC', $name)->event_id;
}

/** A claim of the ambient brand with a fixed creation time. */
function unplacedOverviewClaim(string $eventId, ClaimState $state, int $quantity = 1, string $createdAt = '2026-10-15 09:00:00'): ResourceClaim
{
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [(string) Str::ulid()], $quantity, $state);
    ResourceClaim::withoutBrandScope()->whereKey($claim->id)->update(['created_at' => $createdAt]);

    return $claim;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
    $this->a = $this->withBrand();
    $this->operator = Operator::query()->findOrFail($this->a->operator_id);
    $this->b = Brand::factory()->for($this->operator)->create();
});

it('groups the open claims per event of the not yet ended windows, with the oldest and the unplaced page\'s count', function (): void {
    $running = unplacedOverviewEvent($this->a, 'Kon A 2026', '2026-10-20 08:00:00', '2026-10-22 16:00:00');
    $ended = unplacedOverviewEvent($this->a, 'Kon A 2025', '2026-10-10 08:00:00', '2026-10-12 16:00:00');
    $this->withBrand($this->a);
    $type = ResourceType::factory()->forEvent($running)->create();
    $hall = seatingPublishedPlan($running, $type, 3);
    $window = seatingWindow($running);

    unplacedOverviewClaim($running, ClaimState::Unplaced, 1, '2026-10-16 18:00:00');
    unplacedOverviewClaim($running, ClaimState::Unplaced, 2, '2026-10-15 09:00:00');
    // A placed claim holding one of its two seats is still open.
    $partial = unplacedOverviewClaim($running, ClaimState::Placed, 2, '2026-10-16 08:00:00');
    seatingBooking($hall['places'][0], $window, $partial->registration_id, $partial);
    // Not open: released, and a placed claim holding all its seats.
    unplacedOverviewClaim($running, ClaimState::Released);
    seatingOccupy($hall['places'][1]);
    // Not listed: the window of this event has ended.
    unplacedOverviewClaim($ended, ClaimState::Unplaced);
    // Not listed: no window at all (the unplaced page would answer 404).
    unplacedOverviewClaim((string) Str::ulid(), ClaimState::Unplaced);

    $this->withBrand($this->b);
    $upcoming = unplacedOverviewEvent($this->b, 'Kon B 2026', '2026-11-20 08:00:00', '2026-11-22 16:00:00');
    unplacedOverviewClaim($upcoming, ClaimState::Unplaced, 1, '2026-10-17 07:00:00');

    $rows = app(ActionDispatcher::class)->as(Actor::system('resources:test'))
        ->query(UnplacedClaimsOverviewQuery::class, [$this->a->id, $this->b->id])
        ->toBase()->get()->keyBy('event_id');

    expect($rows->keys()->sort()->values()->all())->toBe(collect([$running, $upcoming])->sort()->values()->all())
        ->and((int) $rows[$running]->claims)->toBe(3)
        ->and($rows[$running]->event_name)->toBe('Kon A 2026')
        ->and($rows[$running]->brand_id)->toBe($this->a->id)
        ->and(CarbonImmutable::parse($rows[$running]->oldest_at, 'UTC')->toDateTimeString())->toBe('2026-10-15 09:00:00')
        ->and(CarbonImmutable::parse($rows[$running]->starts_at, 'UTC')->toDateTimeString())->toBe('2026-10-20 08:00:00')
        ->and((int) $rows[$upcoming]->claims)->toBe(1)
        ->and($rows[$upcoming]->brand_id)->toBe($this->b->id);

    // The overview and the page the item links to agree on what "open" means.
    $dispatcher = app(ActionDispatcher::class)->as(Actor::system('resources:test'));
    expect($dispatcher->query(UnplacedClaimsQuery::class, [$this->a->id], $running)->count())->toBe((int) $rows[$running]->claims)
        ->and($dispatcher->query(UnplacedClaimsQuery::class, [$this->b->id], $upcoming)->count())->toBe((int) $rows[$upcoming]->claims);
});

it('reads everything in one grouped query', function (): void {
    $one = unplacedOverviewEvent($this->a, 'One', '2026-10-20 08:00:00', '2026-10-22 16:00:00');
    $two = unplacedOverviewEvent($this->a, 'Two', '2026-11-20 08:00:00', '2026-11-22 16:00:00');
    $this->withBrand($this->a);
    unplacedOverviewClaim($one, ClaimState::Unplaced);
    unplacedOverviewClaim($two, ClaimState::Unplaced);
    $builder = app(ActionDispatcher::class)->as(Actor::system('resources:test'))
        ->query(UnplacedClaimsOverviewQuery::class, [$this->a->id, $this->b->id]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $rows = $builder->toBase()->get();
    $selects = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'resource_claims'));
    DB::disableQueryLog();

    expect($rows)->toHaveCount(2)
        ->and($selects)->toHaveCount(1);
});

it('keeps a brand user to the brands they work in, on all three dashboard reads', function (): void {
    $eventB = unplacedOverviewEvent($this->b, 'Kon B 2026', '2026-11-20 08:00:00', '2026-11-22 16:00:00');
    $this->withBrand($this->b);
    $type = ResourceType::factory()->forEvent($eventB)->create();
    seatingPublishedPlan($eventB, $type, 2);
    unplacedOverviewClaim($eventB, ClaimState::Unplaced);

    $desk = brandConsoleUser($this->a, ['platform.access-admin', 'resources.view-resources']);
    resourcesConsoleSignIn($this->operator, $desk, $this->a->id);
    $dispatcher = app(ActionDispatcher::class)->as(Actor::fromPrincipal($desk));
    $brandIds = [$this->a->id, $this->b->id];

    expect($dispatcher->query(UnplacedClaimsOverviewQuery::class, $brandIds)->toBase()->get())->toHaveCount(0)
        ->and($dispatcher->query(UnplacedClaimsQuery::class, $brandIds, $eventB)->count())->toBe(0)
        ->and($dispatcher->query(EventPlanSeatsQuery::class, $brandIds, $eventB)->toBase()->get())->toHaveCount(0);
});
