<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Identity\Queries\NewMembersQuery;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;

/**
 * Identity's "Neue Mitglieder" card (step-5 §6): new brand members per
 * bucket and the members in all, per brand; the capability; brand
 * isolation. The clock stands at 2026-10-17 12:00 UTC.
 */
function newMembersCardUrl(): string
{
    return 'http://admin.dash-members.test/admin/dashboard/identity/new-members';
}

function newMembersJoin(Brand $brand, string $at): void
{
    BrandMembership::factory()->create([
        'user_id' => User::factory()->create()->getKey(),
        'brand_id' => $brand->getKey(),
        'first_seen_at' => CarbonImmutable::parse($at, 'UTC'),
    ]);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
});

it('offers the card to a reader of accounts and counts new and all members per brand', function (): void {
    [$operator, $reader] = dashboardConsoleOperator(['identity.view-users'], 'admin.dash-members.test');
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Members A']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Members B']);
    newMembersJoin($a, '2026-10-16 10:00:00');
    newMembersJoin($a, '2026-07-01 10:00:00');
    newMembersJoin($b, '2026-10-17 09:00:00');

    $this->actingAs($reader)->get('http://admin.dash-members.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => collect($cards)->contains(
            fn (array $card): bool => $card['key'] === 'identity.new-members' && $card['zone'] === 'community',
        )));
    app()->forgetScopedInstances();

    $response = dashboardCardResponse($reader, newMembersCardUrl().'?period=30d')->assertOk();
    $breakdown = collect($response->json('breakdown'))->keyBy('brandName');

    expect($response->json('total'))->toBe(2)
        ->and($breakdown['Members A']['count'])->toBe(1)
        ->and($breakdown['Members A']['extra'])->toBe(2)
        ->and($breakdown['Members B']['count'])->toBe(1);
});

it('shows a brand user only their brand', function (): void {
    [$operator] = dashboardConsoleOperator([], 'admin.dash-members.test');
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Mine']);
    $sibling = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Sibling']);
    newMembersJoin($mine, '2026-10-16 10:00:00');
    newMembersJoin($sibling, '2026-10-16 10:00:00');
    $user = brandConsoleUser($mine, ['platform.access-admin', 'identity.view-users']);

    $names = collect(dashboardCardResponse($user, newMembersCardUrl())->assertOk()->json('breakdown'))->pluck('brandName')->all();

    expect($names)->toBe(['Mine']);
});

it('refuses the figures without the capability', function (): void {
    Log::spy();
    [, $other] = dashboardConsoleOperator([], 'admin.dash-members.test');

    dashboardCardResponse($other, newMembersCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(NewMembersQuery::class);
});

it('reads nothing for a person whose console scope is not resolved', function (): void {
    $brand = Brand::factory()->create();
    newMembersJoin($brand, '2026-10-16 10:00:00');
    $user = User::factory()->create();

    expect((new NewMembersQuery)->for(Actor::fromPrincipal($user), [$brand->getKey()])->count())->toBe(0)
        ->and((new NewMembersQuery)->for(Actor::system('test:new-members'), [$brand->getKey()])->count())->toBe(1);
});
