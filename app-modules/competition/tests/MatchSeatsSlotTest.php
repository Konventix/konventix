<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Pages\MatchSeatsSlot;
use Konventix\Identity\Models\User;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * #815: the match page's way to the seat plan. Competition declares the slot,
 * shows it to the two sides only, and hands the event and the handles on both
 * rosters; a probe contribution here stands in for Resources' link and hands
 * the context straight back. Needs `npm run build` first (`.ai/rules/tests.md`).
 */
function matchSeatsUrl(array $scene): string
{
    $slug = (string) EventSummary::query()->where('event_id', $scene['competition']->event_id)->value('slug');

    return "/events/{$slug}/tournaments/{$scene['competition']->slug}/matches/{$scene['match']->id}";
}

function matchSeatsProbe(): void
{
    app(SlotRegistry::class)->add(
        slot: MatchSeatsSlot::SLOT,
        module: 'competition',
        component: 'competition/test/SeatsProbe',
        props: static fn (array $context): array => $context,
    );
}

it('gives a side the slot with the event and the handles of both rosters', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    competitionPublicEvent($brand->getKey(), $scene['competition']->event_id);
    competitionParticipantName((string) $scene['sideA']->getKey(), 'Karl', 'KarlA');
    competitionParticipantName((string) $scene['sideB']->getKey(), 'Coda', 'big.coda');
    matchSeatsProbe();

    $this->actingAs($scene['sideA'])->get(matchSeatsUrl($scene))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('competition/Match')
            ->has('seats', 1)
            ->where('seats.0.component', 'competition/test/SeatsProbe')
            ->where('seats.0.props.eventId', (string) $scene['competition']->event_id)
            ->where('seats.0.props.handles', ['big.coda', 'KarlA']));
});

it('gives no slot to a spectator, a stranger or a guest', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    competitionPublicEvent($brand->getKey(), $scene['competition']->event_id);
    $spectator = competitionRoomEntrant($scene['competition']);
    matchSeatsProbe();
    $url = matchSeatsUrl($scene);

    $this->actingAs($spectator)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->has('seats', 0));
    $this->app->forgetScopedInstances();

    $this->actingAs(User::factory()->create())->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->has('seats', 0));
    $this->app->forgetScopedInstances();

    auth()->logout();
    $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->has('seats', 0));
});
