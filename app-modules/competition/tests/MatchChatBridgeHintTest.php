<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\GameOps\Events\SessionUnhealthy;

/**
 * Spec A4.2 / A6: the match page tells a reader that what they write is
 * also shown in the game server — while the match's GameOps session is live
 * (or live and unhealthy) on TMT2, and otherwise not at all. Learned from
 * Competition's own `MatchServer` projection, fed here by GameOps' events
 * the way GameOps emits them, never by asking GameOps.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    ['match' => $this->match, 'sides' => $this->sides, 'competition' => $this->competition] = chatBridgeMatch($this->brand, ['slug' => 'main-cup']);
    competitionPublicEvent((string) $this->brand->getKey(), $this->competition->event_id);
    $this->match->forceFill(['state' => MatchState::Scheduled, 'scheduled_at' => now()->addMinutes(5)])->save();
    $this->url = '/events/event-'.strtolower($this->competition->event_id).'/tournaments/main-cup/matches/'.$this->match->id;
});

function matchChatBridgeHintLive(CompetitionMatch $match): void
{
    event(new MatchSessionLive(
        matchSessionId: '01JSESSION0000000000000000',
        competitionMatchId: $match->id,
        brandId: $match->brand_id,
        deploymentId: '01JDEPLOYMENT0000000000000',
        connectHost: '10.99.142.111',
        connectPort: 27015,
        tvPort: 27020,
        serverPassword: null,
        startedAt: now()->subMinute()->toIso8601String(),
    ));
}

it('says nothing while there is no GameOps session', function (): void {
    $this->actingAs($this->sides[1])->get($this->url)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('competition/Match')->where('page.gameChatBridged', false));
});

it('says the chat is shown in the game while the session is live, and still while it is unhealthy', function (): void {
    matchChatBridgeHintLive($this->match);

    $this->actingAs($this->sides[1])->get($this->url)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('page.gameChatBridged', true));

    event(new SessionUnhealthy(
        matchSessionId: '01JSESSION0000000000000000',
        competitionMatchId: $this->match->id,
        brandId: $this->match->brand_id,
        lastSeenAt: now()->subMinutes(11)->toIso8601String(),
        detectedAt: now()->toIso8601String(),
    ));
    $this->app->forgetScopedInstances();

    $this->actingAs($this->sides[1])->get($this->url)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('page.gameChatBridged', true));
});

it('says nothing once the session failed', function (): void {
    matchChatBridgeHintLive($this->match);
    event(new MatchSessionFailed(
        matchSessionId: '01JSESSION0000000000000000',
        competitionMatchId: $this->match->id,
        brandId: $this->match->brand_id,
        reason: 'lease_expired',
        failedAt: now()->toIso8601String(),
    ));

    $this->actingAs($this->sides[1])->get($this->url)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('page.gameChatBridged', false));
});

it('says it for a match that is still pending, where the room is writable and the relay works', function (): void {
    matchChatBridgeHintLive($this->match);
    $this->match->forceFill(['state' => MatchState::Pending])->save();

    $this->actingAs($this->sides[1])->get($this->url)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('page.gameChatBridged', true));
});

it('says it to the desk as well', function (): void {
    matchChatBridgeHintLive($this->match);

    $this->actingAs(chatBridgeStaff($this->brand))->get($this->url)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('page.gameChatBridged', true));
});

it('says nothing for a finished or cancelled match, whatever the session projection still says', function (MatchState $state): void {
    matchChatBridgeHintLive($this->match);
    $this->match->forceFill(['state' => $state])->save();

    $this->actingAs($this->sides[1])->get($this->url)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('page.gameChatBridged', false));
})->with([MatchState::Finished, MatchState::Cancelled]);

it('does not tell a guest or a non-reader that a game session is live', function (): void {
    matchChatBridgeHintLive($this->match);

    $this->get($this->url)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('page.gameChatBridged', false));

    $this->actingAs(communityWallMakeAccount((string) $this->brand->getKey(), 'bystander'))->get($this->url)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('page.gameChatBridged', false));
});
