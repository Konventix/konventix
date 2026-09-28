<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Staffing\Data\ShiftInput;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\Team;

/**
 * An event read model in the current brand: Fri 20 Nov 15:00 to Sun 22 Nov
 * 11:00 (stored as given, UTC), Europe/Berlin, two programme days.
 */
function staffingSummary(): EventSummary
{
    $summary = new EventSummary([
        'event_id' => (string) Str::ulid(), 'name' => 'Kon Fest', 'slug' => 'kon-fest', 'timezone' => 'Europe/Berlin',
        'starts_at' => '2026-11-20 15:00:00', 'ends_at' => '2026-11-22 11:00:00',
        'days' => [['day_id' => 'd1', 'date' => '2026-11-20', 'sequence' => 1, 'label' => 'Fr'], ['day_id' => 'd2', 'date' => '2026-11-21', 'sequence' => 2, 'label' => 'Sa']],
    ]);
    $summary->save();

    return $summary;
}

/**
 * @param  list<array<string, mixed>>|null  $roles
 */
function staffingInput(string $teamId, string $start = '2026-11-20T18:00:00', string $end = '2026-11-20T22:00:00', ?array $roles = null): ShiftInput
{
    return ShiftInput::from([
        'teamId' => $teamId, 'title' => 'Evening door', 'startsAt' => $start, 'endsAt' => $end,
        'roles' => $roles ?? [['name' => 'Scanner', 'admissionRole' => 'crew', 'requiredHeadcount' => 2]],
    ]);
}

/**
 * A role on a published shift of a fresh team; the team opts into approval on request.
 */
function staffingTestRole(bool $requiresApproval = false, int $headcount = 1): ShiftRole
{
    $team = Team::factory()->when($requiresApproval, fn ($f) => $f->requiringApproval())->create();
    $shift = Shift::factory()->forTeam($team)->create();

    return ShiftRole::factory()->forShift($shift)->needing($headcount)->create();
}
