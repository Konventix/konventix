<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Competition\Models\EventSummary;
use Konventix\Identity\Models\User;

/**
 * Spec A6: the competition page's Chat tab and the match page's chat panel
 * exist for readers of the room only — Competition decides who, Community
 * contributes the panel through a UI slot. Needs `npm run build` first
 * (`.ai/rules/tests.md`).
 */
function chatPanelUrls(array $scene): array
{
    $slug = (string) EventSummary::query()->where('event_id', $scene['competition']->event_id)->value('slug');
    $base = "/events/{$slug}/tournaments/{$scene['competition']->slug}";

    return [$base, "{$base}/matches/{$scene['match']->id}"];
}

it('gives both sides the match chat and the competition chat, with the room endpoints and the side names', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    competitionPublicEvent($brand->getKey(), $scene['competition']->event_id);
    [$competitionUrl, $matchUrl] = chatPanelUrls($scene);
    $matchId = $scene['match']->id;

    $this->actingAs($scene['sideA'])->get($matchUrl)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('competition/Match')
            ->has('chat', 1)
            ->where('chat.0.component', 'community/rooms/RoomPanel')
            ->where('chat.0.props.kind', 'match')
            ->where('chat.0.props.messagesUrl', "/live/rooms/match/{$matchId}/messages")
            ->where('chat.0.props.postUrl', "/live/rooms/match/{$matchId}/messages")
            ->where('chat.0.props.readUrl', "/live/rooms/match/{$matchId}/read")
            ->where('chat.0.props.presenceUrl', "/live/rooms/match/{$matchId}/presence")
            ->has('chat.0.props.sideNames', 2));

    $this->app->forgetScopedInstances();

    $this->actingAs($scene['sideB'])->get($competitionUrl)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('competition/Competition')
            ->has('chat', 1)
            ->where('chat.0.props.kind', 'competition'));
});

it('gives no chat to a spectator, a stranger or a guest — on the match page not even another entrant', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    competitionPublicEvent($brand->getKey(), $scene['competition']->event_id);
    $spectator = competitionRoomEntrant($scene['competition']);
    [$competitionUrl, $matchUrl] = chatPanelUrls($scene);

    $this->actingAs($spectator)->get($matchUrl)->assertOk()->assertInertia(fn (Assert $page) => $page->has('chat', 0));
    $this->app->forgetScopedInstances();

    $this->actingAs(User::factory()->create())->get($competitionUrl)->assertOk()->assertInertia(fn (Assert $page) => $page->has('chat', 0));
    $this->app->forgetScopedInstances();

    auth()->logout();
    $this->get($matchUrl)->assertOk()->assertInertia(fn (Assert $page) => $page->has('chat', 0));
});

it('gives no chat while community is off for the brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    competitionPublicEvent($brand->getKey(), $scene['competition']->event_id);
    [, $matchUrl] = chatPanelUrls($scene);

    $this->actingAs($scene['sideA'])->get($matchUrl)->assertOk()->assertInertia(fn (Assert $page) => $page->has('chat', 0));
});
