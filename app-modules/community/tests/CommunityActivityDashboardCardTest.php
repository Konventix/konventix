<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Konventix\Community\Enums\MessageSource;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Queries\CommunityActivityQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Dashboard\InteractionActivity;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Models\InteractionReaction;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Community's activity card (step-5 §6, R72): posts per bucket (lines and
 * visible comments on community subjects) and the active members of the
 * period, each person counted once.
 */
function communityActivityCardUrl(): string
{
    return 'http://admin.dash-community.test/admin/dashboard/community/activity?period=30d';
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
});

it('counts lines and visible comments as posts and each active person once', function (): void {
    [$operator, $moderator] = dashboardConsoleOperator(['community.moderate-community'], 'admin.dash-community.test');
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $this->activateModule('community', $brand);
    $ada = User::factory()->create();
    $at = CarbonImmutable::parse('2026-10-16 10:00:00', 'UTC');
    $room = Room::factory()->create(['brand_id' => $brand->getKey()]);

    Message::factory()->create(['room_id' => $room->getKey(), 'brand_id' => $brand->getKey(), 'author_user_id' => $ada->getKey(), 'created_at' => $at]);
    Message::factory()->create(['room_id' => $room->getKey(), 'brand_id' => $brand->getKey(), 'author_user_id' => $ada->getKey(), 'created_at' => $at, 'deleted_at' => $at]);
    InteractionComment::factory()->create(['brand_id' => $brand->getKey(), 'module' => 'community', 'author_user_id' => $ada->getKey(), 'state' => CommentState::Visible, 'created_at' => $at]);
    InteractionComment::factory()->create(['brand_id' => $brand->getKey(), 'module' => 'community', 'author_user_id' => User::factory()->create()->getKey(), 'state' => CommentState::Removed, 'created_at' => $at]);
    InteractionComment::factory()->create(['brand_id' => $brand->getKey(), 'module' => 'gallery', 'author_user_id' => User::factory()->create()->getKey(), 'state' => CommentState::Visible, 'created_at' => $at]);

    $response = dashboardCardResponse($moderator, communityActivityCardUrl())->assertOk();

    // One line (the deleted one is not a post) + one visible community
    // comment; the removed comment and the gallery comment do not count, and
    // only Ada was active (ruling 2: a removed comment makes nobody active).
    expect($response->json('total'))->toBe(2)
        ->and(collect($response->json('breakdown'))->firstWhere('brandId', $brand->getKey())['extra'])->toBe(1);
});

it('counts a reacting person as active', function (): void {
    [$operator, $moderator] = dashboardConsoleOperator(['community.moderate-community'], 'admin.dash-community.test');
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $this->activateModule('community', $brand);
    $at = CarbonImmutable::parse('2026-10-16 10:00:00', 'UTC');
    // `brand_id` and `created_at` are not mass-assignable on a reaction.
    InteractionReaction::factory()->make(['module' => 'community', 'user_id' => User::factory()->create()->getKey()])->forceFill(['brand_id' => $brand->getKey(), 'created_at' => $at])->save();

    $response = dashboardCardResponse($moderator, communityActivityCardUrl())->assertOk();

    expect($response->json('total'))->toBe(0)
        ->and(collect($response->json('breakdown'))->firstWhere('brandId', $brand->getKey())['extra'])->toBe(1);
});

it('counts neither post nor activity for deleted lines, held comments or rows outside the period', function (): void {
    [$operator, $moderator] = dashboardConsoleOperator(['community.moderate-community'], 'admin.dash-community.test');
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $this->activateModule('community', $brand);
    $room = Room::factory()->create(['brand_id' => $brand->getKey()]);
    $inside = CarbonImmutable::parse('2026-10-16 10:00:00', 'UTC');
    $outside = CarbonImmutable::parse('2026-06-01 10:00:00', 'UTC');
    $deleter = User::factory()->create();
    $holder = User::factory()->create();
    $early = User::factory()->create();

    // (a) the only line of this person is deleted
    Message::factory()->create(['room_id' => $room->getKey(), 'brand_id' => $brand->getKey(), 'author_user_id' => $deleter->getKey(), 'created_at' => $inside, 'deleted_at' => $inside]);
    // (b) a held comment
    InteractionComment::factory()->create(['brand_id' => $brand->getKey(), 'module' => 'community', 'author_user_id' => $holder->getKey(), 'state' => CommentState::Pending, 'created_at' => $inside]);
    // (c) a line and a comment before the period
    Message::factory()->create(['room_id' => $room->getKey(), 'brand_id' => $brand->getKey(), 'author_user_id' => $early->getKey(), 'created_at' => $outside]);
    InteractionComment::factory()->create(['brand_id' => $brand->getKey(), 'module' => 'community', 'author_user_id' => $early->getKey(), 'state' => CommentState::Visible, 'created_at' => $outside]);

    $response = dashboardCardResponse($moderator, communityActivityCardUrl())->assertOk();

    expect($response->json('total'))->toBe(0)
        ->and(collect($response->json('breakdown'))->firstWhere('brandId', $brand->getKey())['extra'])->toBe(0);
});

it('counts only what people typed, not match-timeline or game-server lines', function (): void {
    [$operator, $moderator] = dashboardConsoleOperator(['community.moderate-community'], 'admin.dash-community.test');
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $this->activateModule('community', $brand);
    $room = Room::factory()->create(['brand_id' => $brand->getKey()]);
    $at = CarbonImmutable::parse('2026-10-16 10:00:00', 'UTC');
    $ada = User::factory()->create();

    Message::factory()->create(['room_id' => $room->getKey(), 'brand_id' => $brand->getKey(), 'author_user_id' => $ada->getKey(), 'created_at' => $at]);
    Message::factory()->system('match.started')->create(['room_id' => $room->getKey(), 'brand_id' => $brand->getKey(), 'created_at' => $at]);
    Message::factory()->create(['room_id' => $room->getKey(), 'brand_id' => $brand->getKey(), 'source' => MessageSource::Game, 'author_user_id' => User::factory()->create()->getKey(), 'created_at' => $at]);

    $response = dashboardCardResponse($moderator, communityActivityCardUrl())->assertOk();

    expect($response->json('total'))->toBe(1)
        ->and(collect($response->json('breakdown'))->firstWhere('brandId', $brand->getKey())['extra'])->toBe(1);
});

it('shows a brand user only their brand', function (): void {
    [$operator] = dashboardConsoleOperator([], 'admin.dash-community.test');
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Mine']);
    $sibling = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Sibling']);
    $this->activateModule('community', $mine);
    $this->activateModule('community', $sibling);
    $at = CarbonImmutable::parse('2026-10-16 10:00:00', 'UTC');

    foreach ([$mine, $sibling] as $brand) {
        $room = Room::factory()->create(['brand_id' => $brand->getKey()]);
        Message::factory()->create(['room_id' => $room->getKey(), 'brand_id' => $brand->getKey(), 'created_at' => $at]);
    }

    Message::factory()->create(['room_id' => Room::query()->withoutGlobalScopes()->where('brand_id', $sibling->getKey())->value('id'), 'brand_id' => $sibling->getKey(), 'created_at' => $at]);
    $user = brandConsoleUser($mine, ['platform.access-admin', 'community.moderate-community']);

    $response = dashboardCardResponse($user, communityActivityCardUrl())->assertOk();

    expect($response->json('total'))->toBe(1)
        ->and(collect($response->json('breakdown'))->pluck('brandId')->all())->toBe([$mine->getKey()]);
});

it('refuses the figures without the moderation capability', function (): void {
    Log::spy();
    [$operator, $other] = dashboardConsoleOperator([], 'admin.dash-community.test');
    $this->activateModule('community', Brand::factory()->create(['operator_id' => $operator->getKey()]));

    dashboardCardResponse($other, communityActivityCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(CommunityActivityQuery::class);
});

it('reads nothing for a person whose console scope is not resolved', function (): void {
    $brand = Brand::factory()->create();
    Message::factory()->create(['room_id' => Room::factory()->create(['brand_id' => $brand->getKey()])->getKey(), 'brand_id' => $brand->getKey()]);
    $user = User::factory()->create();

    expect((new CommunityActivityQuery)->for(Actor::fromPrincipal($user), [$brand->getKey()])->count())->toBe(0)
        ->and((new CommunityActivityQuery)->for(Actor::system('test:community-activity'), [$brand->getKey()])->count())->toBe(1);
});

it('reads no interaction rows of a brand outside the reader\'s console scope, and a system actor reads them (#560)', function (): void {
    $brand = Brand::factory()->create();
    $at = CarbonImmutable::parse('2026-10-16 10:00:00', 'UTC');
    InteractionComment::factory()->create(['brand_id' => $brand->getKey(), 'module' => 'community', 'author_user_id' => User::factory()->create()->getKey(), 'state' => CommentState::Visible, 'created_at' => $at]);
    // `brand_id` and `created_at` are not mass-assignable on a reaction.
    InteractionReaction::factory()->make(['module' => 'community', 'user_id' => User::factory()->create()->getKey()])->forceFill(['brand_id' => $brand->getKey(), 'created_at' => $at])->save();
    $interactions = app(InteractionActivity::class);
    $person = Actor::fromPrincipal(User::factory()->create());
    $system = Actor::system('community:test');

    expect($interactions->visibleComments($person, $brand->getKey(), 'community')->count())->toBe(0)
        ->and($interactions->reactions($person, $brand->getKey(), 'community')->count())->toBe(0)
        ->and($interactions->visibleComments($system, $brand->getKey(), 'community')->count())->toBe(1)
        ->and($interactions->reactions($system, $brand->getKey(), 'community')->count())->toBe(1);
});

it('keeps a sibling brand\'s interaction rows from a brand user\'s resolved scope (#560)', function (): void {
    [$operator] = dashboardConsoleOperator([], 'admin.dash-community.test');
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $sibling = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $at = CarbonImmutable::parse('2026-10-16 10:00:00', 'UTC');

    foreach ([$mine, $sibling] as $brand) {
        InteractionComment::factory()->create(['brand_id' => $brand->getKey(), 'module' => 'community', 'author_user_id' => User::factory()->create()->getKey(), 'state' => CommentState::Visible, 'created_at' => $at]);
        InteractionReaction::factory()->make(['module' => 'community', 'user_id' => User::factory()->create()->getKey()])->forceFill(['brand_id' => $brand->getKey(), 'created_at' => $at])->save();
    }

    $user = brandConsoleUser($mine, ['platform.access-admin', 'community.moderate-community']);
    app(ConsoleScope::class)->resolve($operator, $user);
    app(ConsoleScope::class)->activate($mine->getKey());
    $interactions = app(InteractionActivity::class);
    $person = Actor::fromPrincipal($user);

    expect($interactions->visibleComments($person, $mine->getKey(), 'community')->count())->toBe(1)
        ->and($interactions->visibleComments($person, $sibling->getKey(), 'community')->count())->toBe(0)
        ->and($interactions->reactions($person, $mine->getKey(), 'community')->count())->toBe(1)
        ->and($interactions->reactions($person, $sibling->getKey(), 'community')->count())->toBe(0);

    app()->forgetScopedInstances();
});
