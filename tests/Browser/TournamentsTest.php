<?php

declare(strict_types=1);

use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Enums\CheckInMode;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Identity\Models\User;

/**
 * Checking in from "my tournaments" (#754): a team captain whose
 * tournament has self-service check-in open presses the button on their
 * entry. The world is the competition module's own test world
 * (`competitionPublicEvent()`, `competitionEligibleUser()` in
 * app-modules/competition/tests/Helpers.php): an event, a ticket holder, a
 * team of one entered in a tournament that starts in two hours.
 */
it('checks a team in from my tournaments', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    $eventId = competitionPublicEvent($brand->getKey());
    $competition = Competition::factory()->create([
        'discipline_id' => Discipline::factory()->teamSize(1)->create()->getKey(),
        'event_id' => $eventId,
        'name' => 'Duel Cup',
        'check_in_mode' => CheckInMode::SelfService,
        'check_in_opens_minutes_before' => 180,
        'starts_at' => now()->addHours(2),
    ]);

    $captain = User::factory()->create();
    competitionEligibleUser($eventId, $brand->getKey(), (string) $captain->getKey());
    $team = app(CreateTeam::class)->handle($brand->getKey(), $eventId, 'Solo Squad', (string) $captain->getKey());
    $entrant = app(EnterCompetition::class)->handle($competition, $team->refresh());

    $this->actingAs($captain);

    $page = browserOpen(browserUrl('/my/tournaments'));

    $page->assertSee('Duel Cup')
        ->assertSee('Signed up');
    browserPress($page, 'Check in');

    // The page follows the click first, the database after.
    $page->assertSee('Checked in')
        ->assertNoJavaScriptErrors();

    expect($entrant->refresh()->state)->toBe(EntrantState::CheckedIn);
});
