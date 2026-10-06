<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchHistoryEntry;

/**
 * Spec A8, the desk's side: `desk_confirm` files a game-server result
 * straight into the desk's queue, `sides_confirm` after the window. The desk
 * confirms (recorded through `RecordResultAtDesk`) or rejects (a history
 * note; the match is left to normal reporting).
 */
beforeEach(function (): void {
    $this->travelTo('2026-11-21 19:40:00');
    $this->brand = $this->withBrand();
    ['match' => $this->match, 'sides' => $sides, 'competition' => $this->competition] = serverResultMatch($this->brand, disciplineMode: 'desk_confirm');
    [$this->a, $this->b] = array_values($sides);
    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));
    [, $this->desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.record-results']);
});

it('lists the server result in the desk\'s queue', function (): void {
    $this->actingAs($this->desk)
        ->get("http://admin.tournaments.test/admin/competitions/{$this->competition->id}/desk")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/competitions/desk/Desk')
            ->has('desk.serverResults', 1)
            ->where('desk.serverResults.0.matchId', $this->match->id)
            ->where('desk.serverResults.0.scores.1', 2)
            ->where('desk.serverResults.0.scores.2', 1));
});

it('keeps a result out of the queue once its match is cancelled, though it was filed already escalated', function (): void {
    CompetitionMatch::withoutBrandScope()->whereKey($this->match->id)->update(['state' => MatchState::Cancelled->value]);

    // The tick never sees a `desk_confirm` report (it is escalated on filing),
    // so the report is still there; the queue must not show it.
    expect(serverResultPending($this->match))->not->toBeNull();

    $this->actingAs($this->desk)
        ->get("http://admin.tournaments.test/admin/competitions/{$this->competition->id}/desk")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('desk.serverResults', 0));
});

it('records a confirmed server result through the desk, once', function (): void {
    Event::fake([MatchFinished::class]);
    $url = "http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/confirm";

    $this->actingAs($this->desk)->post($url)->assertSessionHasNoErrors()->assertRedirect();
    $this->actingAs($this->desk)->post($url)->assertSessionHasErrors('desk');

    $match = $this->match->fresh();
    expect($match->state)->toBe(MatchState::Finished)
        ->and($match->winner_entrant_id)->toBe($this->a)
        ->and(serverResultPending($match))->toBeNull()
        ->and(serverResultHistory($match))->toBe(['server_result_pending', 'server_result_confirmed', 'recorded']);
    Event::assertDispatchedTimes(MatchFinished::class, 1);
});

it('rejects a server result with a note and leaves the match to normal reporting', function (): void {
    $this->actingAs($this->desk)
        ->post("http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/reject", ['note' => 'Server crashed in map 2.'])
        ->assertSessionHasNoErrors();

    $entry = MatchHistoryEntry::withoutBrandScope()->where('competition_match_id', $this->match->id)->orderByDesc('created_at')->orderByDesc('id')->first();

    expect($this->match->fresh()->state)->toBe(MatchState::Scheduled)
        ->and(serverResultPending($this->match))->toBeNull()
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'server_result_rejected'])
        ->and($entry->payloadData()->note)->toBe('Server crashed in map 2.');
});

it('does not file the same result again when the game server redelivers it after the desk rejected it', function (): void {
    $this->actingAs($this->desk)
        ->post("http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/reject")
        ->assertSessionHasNoErrors();

    event(serverResultReported($this->match, [$this->a => 2, $this->b => 1], $this->a));

    expect(serverResultPending($this->match))->toBeNull()
        ->and(serverResultHistory($this->match))->toBe(['server_result_pending', 'server_result_rejected']);
});

it('refuses a console account without RecordResults', function (): void {
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions'], host: 'admin.tournaments.test');

    $this->actingAs($viewer)
        ->post("http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/confirm")
        ->assertForbidden();

    $this->actingAs($viewer)
        ->post("http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/reject")
        ->assertForbidden();

    expect(serverResultPending($this->match))->not->toBeNull();
});

it('sends the desk to the dispute instead when the match is disputed', function (): void {
    $this->match->forceFill(['disputed_at' => now()])->save();

    $this->actingAs($this->desk)
        ->post("http://admin.tournaments.test/admin/competition-matches/{$this->match->id}/server-result/confirm")
        ->assertSessionHasErrors('desk');

    expect($this->match->fresh()->state)->toBe(MatchState::Scheduled);
});
