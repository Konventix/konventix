<?php

declare(strict_types=1);

use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;
use Konventix\Event\Queries\PublicEventsQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Authorization\Exceptions\MissingActor;

/**
 * ADR-0015 for Event's public pages (addendum §3.2): the public list and the
 * legacy-slug redirect read through `PublicEventsQuery` as the named
 * `event:public` actor for a guest. The routes themselves stay pinned by
 * PublicEventIndexTest and EventLandingRouteTest; the venue probe's Query
 * denial is pinned in EventApiTest.
 */
it('reads the public list as the named event:public actor, as a signed-in person, and refuses a missing actor', function (): void {
    $this->withBrand();
    $listed = Event::factory()->published()->create();
    Event::factory()->published()->unlisted()->create();
    Event::factory()->create();
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->query(PublicEventsQuery::class))->toThrow(MissingActor::class)
        ->and($dispatcher->as(Actor::system('event:public'))->query(PublicEventsQuery::class)->pluck('id')->all())->toBe([$listed->id]);

    $this->actingAs(User::factory()->create());
    expect($dispatcher->query(PublicEventsQuery::class)->pluck('id')->all())->toBe([$listed->id]);
});

it('reads every routable event when asked, so an unlisted event keeps its legacy redirect', function (): void {
    $this->withBrand();
    $unlisted = Event::factory()->published()->unlisted()->create(['slug' => 'hidden-26', 'legacy_slug' => 'hidden-2026']);
    $draft = Event::factory()->create(['slug' => 'draft-26', 'legacy_slug' => 'draft-2026']);
    $query = app(ActionDispatcher::class)->as(Actor::system('event:public'));

    expect($query->query(PublicEventsQuery::class, true)->pluck('id')->all())->toEqualCanonicalizing([$unlisted->id])
        ->and($query->query(PublicEventsQuery::class, true)->where('legacy_slug', 'draft-2026')->exists())->toBeFalse();

    $this->get('/events/hidden-2026')
        ->assertStatus(301)
        ->assertRedirect('/events/hidden-26');
    $this->get('/events/draft-2026')->assertNotFound();
    expect($draft->refresh()->state)->toBe(EventLifecycleState::Draft)
        ->and($query->query(PublicEventsQuery::class, true)->where('slug', 'draft-26')->exists())->toBeFalse();
});

it('lists the public events for a signed-in person too', function (): void {
    $this->withBrand();
    $event = Event::factory()->published()->create();

    $this->actingAs(User::factory()->create())
        ->get('/events')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('upcoming.0.slug', $event->slug));
});

it('refuses the public Query to an API token actor', function (): void {
    [, $token] = apiTokenFor(['event.view-events']);
    $this->withBrand();

    // `platform.authenticated` is for people; a token is not one (Actor::can).
    expect(fn () => app(ActionDispatcher::class)->as(Actor::fromPrincipal($token))->query(PublicEventsQuery::class))
        ->toThrow(AuthorizationDenied::class);
});
