<?php

declare(strict_types=1);

use Konventix\Competition\Enums\CompetitionStatus;

/**
 * Controller ruling (0.21.0): a match of a finished or cancelled competition
 * is read-only too, whatever state the match itself was left in.
 */
dataset('ended competition', [CompetitionStatus::Finished, CompetitionStatus::Cancelled]);

it('refuses posts in a pending match of a finished or cancelled competition, and keeps the room readable', function (CompetitionStatus $status): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    $scene = competitionRoomMatch();
    $matchId = $scene['match']->id;
    $url = "/live/rooms/match/{$matchId}/messages";

    $this->actingAs($scene['sideA'])->getJson($url)->assertOk()->assertJsonPath('canWrite', true);

    $scene['competition']->forceFill(['status' => $status])->save();

    $this->actingAs($scene['sideA'])->getJson($url)
        ->assertOk()
        ->assertJsonPath('canWrite', false)
        ->assertJsonPath('readOnlyReason', 'read_only');

    $this->actingAs($scene['sideA'])->postJson($url, ['body' => 'Noch da?'])
        ->assertStatus(422)
        ->assertJsonPath('cause', 'read_only');
})->with('ended competition');
