<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Enums\GameServerResultMode;
use Konventix\Competition\Enums\ResultSubmissionMode;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;

/**
 * Spec A8 (D-CHT-13): the discipline carries the default for a result the
 * game server reports (ADR-0062, the discipline is the source of contest
 * defaults), a competition may override it, and both console forms edit it.
 */
it('follows the discipline unless the competition overrides it', function (): void {
    $this->withBrand();
    $discipline = Discipline::factory()->create(['game_server_results' => 'sides_confirm']);
    $competition = Competition::factory()->create(['discipline_id' => $discipline->id]);

    expect($competition->gameServerResultMode())->toBe(GameServerResultMode::SidesConfirm);

    $competition->forceFill(['game_server_results' => GameServerResultMode::Off])->save();

    expect($competition->refresh()->gameServerResultMode())->toBe(GameServerResultMode::Off)
        ->and($competition->game_server_confirm_minutes)->toBe(10);
});

it('defaults to automatic, today\'s behaviour', function (): void {
    $this->withBrand();

    expect(Competition::factory()->create()->gameServerResultMode())->toBe(GameServerResultMode::Automatic);
});

it('lets the desk confirm where the sides may not submit anything', function (): void {
    $this->withBrand();
    $discipline = Discipline::factory()->create(['game_server_results' => 'sides_confirm']);

    $deskOnly = Competition::factory()->create(['discipline_id' => $discipline->id, 'result_submission_mode' => ResultSubmissionMode::DeskOnly]);
    $participants = Competition::factory()->create(['discipline_id' => $discipline->id, 'result_submission_mode' => ResultSubmissionMode::Participants]);

    expect($deskOnly->gameServerResultModeInEffect())->toBe(GameServerResultMode::DeskConfirm)
        ->and($participants->gameServerResultModeInEffect())->toBe(GameServerResultMode::SidesConfirm);
});

it('saves the discipline default from the discipline form', function (): void {
    $brand = $this->withBrand();
    $gameId = pickerTestAnnounce((string) $brand->getKey());
    $discipline = Discipline::factory()->videoGame($gameId)->create(['slug' => 'cs2-5v5', 'team_size' => 5]);
    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->put("http://admin.tournaments.test/admin/disciplines/{$discipline->getKey()}", [
            'kind' => 'video_game',
            'name' => 'CS2 5v5',
            'slug' => 'cs2-5v5',
            'teamSize' => 5,
            'avgMatchMinutes' => 45,
            'allowDraws' => false,
            'gameId' => $gameId,
            'gameMode' => 'competitive',
            'mapPool' => ['de_mirage'],
            'gameServerResults' => 'desk_confirm',
        ])
        ->assertSessionHasNoErrors();

    expect(Discipline::withoutBrandScope()->find($discipline->id)->game_server_results)->toBe(GameServerResultMode::DeskConfirm);
});

it('saves a competition override and the confirm window, and clears the override back to the discipline', function (): void {
    $brand = $this->withBrand();
    $discipline = Discipline::factory()->create(['game_server_results' => 'automatic']);
    $competition = Competition::factory()->create(['discipline_id' => $discipline->id]);
    $eventId = competitionConsoleEvent($brand, 'SXLan 27', $competition->event_id);
    [, $admin] = competitionOperator();
    $payload = competitionAdminPayload($eventId, $discipline->id, ['slug' => $competition->slug]);

    $this->actingAs($admin)
        ->put('http://admin.tournaments.test/admin/competitions/'.$competition->id, [...$payload, 'gameServerResults' => 'sides_confirm', 'gameServerConfirmMinutes' => 15])
        ->assertSessionHasNoErrors();

    $saved = Competition::withoutBrandScope()->find($competition->id);
    expect($saved->game_server_results)->toBe(GameServerResultMode::SidesConfirm)
        ->and($saved->game_server_confirm_minutes)->toBe(15);

    $this->actingAs($admin)
        ->put('http://admin.tournaments.test/admin/competitions/'.$competition->id, [...$payload, 'gameServerResults' => null, 'gameServerConfirmMinutes' => 10])
        ->assertSessionHasNoErrors();

    expect(Competition::withoutBrandScope()->find($competition->id)->game_server_results)->toBeNull();
});

it('refuses an unknown mode and a confirm window outside 1..120 minutes', function (array $override, string $field): void {
    $brand = $this->withBrand();
    $discipline = Discipline::factory()->create();
    $competition = Competition::factory()->create(['discipline_id' => $discipline->id]);
    $eventId = competitionConsoleEvent($brand, 'SXLan 27', $competition->event_id);
    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->put('http://admin.tournaments.test/admin/competitions/'.$competition->id, competitionAdminPayload($eventId, $discipline->id, ['slug' => $competition->slug, ...$override]))
        ->assertSessionHasErrors($field);
})->with([
    'mode' => [['gameServerResults' => 'whenever'], 'gameServerResults'],
    'zero minutes' => [['gameServerConfirmMinutes' => 0], 'gameServerConfirmMinutes'],
    'two hours and one minute' => [['gameServerConfirmMinutes' => 121], 'gameServerConfirmMinutes'],
]);

it('offers the four modes and tells the form which disciplines run a game', function (): void {
    $brand = $this->withBrand();
    $gameId = pickerTestAnnounce((string) $brand->getKey());
    $withGame = Discipline::factory()->videoGame($gameId)->create(['game_server_results' => 'off', 'game_mode' => 'competitive']);
    $competition = Competition::factory()->create(['discipline_id' => $withGame->id]);
    competitionConsoleEvent($brand, 'SXLan 27', $competition->event_id);
    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->get('http://admin.tournaments.test/admin/competitions/'.$competition->id.'/edit')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('options.gameServerResults', ['automatic', 'sides_confirm', 'desk_confirm', 'off'])
            ->where('competition.gameServerResults', null)
            ->where('competition.gameServerConfirmMinutes', 10)
            ->where('disciplines', fn ($disciplines): bool => collect($disciplines)->contains(
                fn (array $option): bool => $option['id'] === $withGame->id && $option['reportsResults'] === true && $option['gameServerResults'] === 'off',
            )));
});
