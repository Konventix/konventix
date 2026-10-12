<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;

function boardWriteUrl(string $path): string
{
    return 'http://admin.tournaments.test/admin'.$path;
}

function boardWritePause(): array
{
    return ['label' => 'Quiz', 'startsAt' => '2026-11-20T19:00:00+00:00', 'endsAt' => '2026-11-20T20:00:00+00:00', 'kind' => 'stop'];
}

it('writes a stage plan with ManageSchedule and refuses without it', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4);
    $stage = Stage::factory()->create(['competition_id' => $competition->id]);
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-schedule']);
    $plan = ['turnaroundMinutes' => 60, 'reserveMinutes' => 15, 'calibrate' => true, 'roundOverrides' => []];

    $this->actingAs($viewer)->put(boardWriteUrl("/competition-stages/{$stage->id}/plan"), $plan)->assertForbidden();
    $this->actingAs($desk)->put(boardWriteUrl("/competition-stages/{$stage->id}/plan"), $plan)->assertSessionHasNoErrors();

    expect(StagePlan::withoutBrandScope()->where('stage_id', $stage->id)->value('turnaround_minutes'))->toBe(60);
});

it('refuses a plan write on a finished competition as a desk error', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Finished]);
    $stage = Stage::factory()->create(['competition_id' => $competition->id]);
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-schedule']);

    $this->actingAs($desk)
        ->put(boardWriteUrl("/competition-stages/{$stage->id}/plan"), ['turnaroundMinutes' => 60, 'reserveMinutes' => 15, 'calibrate' => true])
        ->assertSessionHasErrors('desk');

    $message = session('errors')->get('desk')[0];

    expect($message)->toBe(__('This tournament is over; its plan can no longer change.'))
        ->not->toMatch('/[0-9A-HJKMNP-TV-Z]{26}/');
});

it('refuses a call to play on a finished competition as a desk error without the id', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Finished]);
    $stage = Stage::factory()->create(['competition_id' => $competition->id]);
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-schedule']);

    $this->actingAs($desk)
        ->post(boardWriteUrl("/competition-stages/{$stage->id}/call-to-play"))
        ->assertSessionHasErrors('desk');

    $message = session('errors')->get('desk')[0];

    expect($message)->toBe(__('This tournament is over; nobody can be asked to play any more.'))
        ->not->toMatch('/[0-9A-HJKMNP-TV-Z]{26}/');
});

it('creates, updates and deletes a pause for an operator\'s event, and 404s a stranger\'s', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    competitionConsoleEvent($brand, 'SXLan 27', $eventId);
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-schedule']);

    $this->actingAs($desk)->post(boardWriteUrl('/competition-pauses'), ['event' => $eventId, ...boardWritePause()])->assertSessionHasNoErrors();
    $pause = CompetitionPause::withoutBrandScope()->firstOrFail();

    $this->actingAs($desk)->put(boardWriteUrl("/competition-pauses/{$pause->id}"), [...boardWritePause(), 'label' => 'Opening'])->assertSessionHasNoErrors();
    expect($pause->refresh()->label)->toBe('Opening');

    $this->actingAs($desk)->delete(boardWriteUrl("/competition-pauses/{$pause->id}"))->assertSessionHasNoErrors();
    expect(CompetitionPause::withoutBrandScope()->count())->toBe(0);

    $this->actingAs($desk)->post(boardWriteUrl('/competition-pauses'), ['event' => (string) Str::ulid(), ...boardWritePause()])->assertNotFound();
});
