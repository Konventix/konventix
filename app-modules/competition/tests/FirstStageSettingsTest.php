<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Konventix\Competition\Actions\GenerateBracket;
use Konventix\Competition\Actions\ScheduleMatch;
use Konventix\Competition\Events\MatchScheduled;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Stage;

/**
 * The first stage takes the typed settings a later stage does (#774):
 * best-of, Swiss rounds, group shape. Validated by the rules of `StageData`,
 * frozen once the bracket is drawn.
 */
function firstStageConsolePut(object $test, Competition $competition, array $overrides): TestResponse
{
    [, $admin] = competitionOperator();

    return $test->actingAs($admin)->put(
        'http://admin.tournaments.test/admin/competitions/'.$competition->getKey(),
        competitionAdminPayload($competition->event_id, $competition->discipline_id, [
            'name' => $competition->name, 'slug' => $competition->slug, ...$overrides,
        ]),
    );
}

it('schedules the first match of a stage set to best-of 3 as best-of 3', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    [$competition] = competitionFieldWithRosters(2, ['event_id' => $eventId]);

    firstStageConsolePut($this, $competition, ['stageSettings' => ['best_of' => 3]])->assertSessionHasNoErrors();

    $stage = Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->sole();
    expect($stage->settings)->toBe(['best_of' => 3]);

    app(GenerateBracket::class)->handle($stage);
    $match = CompetitionMatch::withoutBrandScope()->where('stage_id', $stage->getKey())->where('round', 1)->where('position', 1)->firstOrFail();

    Event::fake([MatchScheduled::class]);
    app(ScheduleMatch::class)->handle($match, CarbonImmutable::parse('2026-11-21 15:00:00', 'UTC'));

    Event::assertDispatched(MatchScheduled::class, fn (MatchScheduled $e): bool => $e->bestOf === 3);
});

it('refuses first-stage settings a later stage would refuse, under stageSettings.*', function (array $settings, string $field): void {
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    [$competition] = competitionFieldWithRosters(2, ['event_id' => $eventId]);

    firstStageConsolePut($this, $competition, ['stageSettings' => $settings])->assertSessionHasErrors($field);

    expect(Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->exists())->toBeFalse();
})->with([
    'best-of 0' => [['best_of' => 0], 'stageSettings.best_of'],
    'best-of 100' => [['best_of' => 100], 'stageSettings.best_of'],
    'best-of text' => [['best_of' => 'many'], 'stageSettings.best_of'],
    'one team per group' => [['group_size' => 1], 'stageSettings.group_size'],
]);

it('takes first-stage settings over the token API and refuses a bad one', function (): void {
    ['secret' => $secret, 'eventId' => $eventId, 'discipline' => $discipline] = competitionApiWorld();
    $headers = apiHeaders($secret);
    $body = [
        'eventId' => $eventId, 'disciplineId' => (string) $discipline->getKey(), 'name' => 'Finals', 'slug' => 'finals',
        'stageName' => 'Playoffs', 'stageFormat' => 'single_elimination', 'stageSettings' => ['best_of' => 3],
        'checkInMode' => 'none', 'checkInOpensMinutesBefore' => 60, 'requiresEventCheckIn' => false,
        'resultSubmissionMode' => 'desk_only', 'proofPolicy' => 'none',
    ];

    $this->postJson(competitionApiPath('competitions'), $body, $headers)
        ->assertCreated()
        ->assertJsonPath('data.stageSettings.best_of', 3);

    $this->postJson(competitionApiPath('competitions'), [...$body, 'slug' => 'finals-2', 'stageSettings' => ['best_of' => 0]], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['stageSettings.best_of']);
});

it('freezes the first stage\'s best-of once the bracket is drawn, and lets an unchanged save through', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand);
    [$competition] = competitionFieldWithRosters(2, ['event_id' => $eventId]);
    firstStageConsolePut($this, $competition, ['stageSettings' => ['best_of' => 3]])->assertSessionHasNoErrors();
    $stage = Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->sole();
    app(GenerateBracket::class)->handle($stage);

    firstStageConsolePut($this, $competition, ['stageSettings' => ['best_of' => 5]])->assertSessionHasErrors('stageSettings.best_of');
    firstStageConsolePut($this, $competition, ['stageSettings' => ['best_of' => 3], 'maxEntrants' => 8])->assertSessionHasNoErrors();

    expect($stage->refresh()->settings)->toBe(['best_of' => 3]);
});
