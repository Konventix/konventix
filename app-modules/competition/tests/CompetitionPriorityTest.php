<?php

declare(strict_types=1);

use Konventix\Competition\Board\BoardProjection;
use Konventix\Competition\Enums\CompetitionPriority;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;

/**
 * #790, D-CMP-63: the priority only orders the rows of the tournament
 * board (priority, then start with unscheduled last, then name).
 */
it('orders the board by priority, then start with nulls last, then name', function (): void {
    $brand = $this->withBrand();
    [$first] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Published, 'name' => 'Zeta Low Early', 'priority' => CompetitionPriority::Low, 'starts_at' => '2026-11-20 10:00:00']);
    $eventId = $first->event_id;
    $make = fn (string $name, CompetitionPriority $priority, ?string $startsAt) => Competition::factory()->create([
        'brand_id' => $brand->getKey(), 'event_id' => $eventId, 'discipline_id' => $first->discipline_id, 'status' => CompetitionStatus::Published,
        'name' => $name, 'slug' => str($name)->slug()->toString(), 'priority' => $priority, 'starts_at' => $startsAt,
    ]);
    $make('Normal Late', CompetitionPriority::Normal, '2026-11-20 20:00:00');
    $make('Normal Early B', CompetitionPriority::Normal, '2026-11-20 12:00:00');
    $make('Normal Early A', CompetitionPriority::Normal, '2026-11-20 12:00:00');
    $make('Normal Unscheduled', CompetitionPriority::Normal, null);
    $make('High Late', CompetitionPriority::High, '2026-11-21 20:00:00');

    $names = array_map(fn ($row) => $row->name, app(BoardProjection::class)->for($brand->getKey(), $eventId)->rows);

    expect($names)->toBe(['High Late', 'Normal Early A', 'Normal Early B', 'Normal Late', 'Normal Unscheduled', 'Zeta Low Early']);
});

it('defaults a competition to normal and saves the priority from the competition form', function (): void {
    $brand = $this->withBrand();
    $discipline = Discipline::factory()->create();
    $competition = Competition::factory()->create(['discipline_id' => $discipline->id]);
    $eventId = competitionConsoleEvent($brand, 'SXLan 27', $competition->event_id);
    [, $admin] = competitionOperator();
    $url = 'http://admin.tournaments.test/admin/competitions/'.$competition->id;

    expect(Competition::withoutBrandScope()->find($competition->id)->priority)->toBe(CompetitionPriority::Normal);

    $payload = competitionAdminPayload($eventId, $discipline->id, ['slug' => $competition->slug, 'priority' => 'high']);
    $this->actingAs($admin)->put($url, $payload)->assertSessionHasNoErrors();
    expect(Competition::withoutBrandScope()->find($competition->id)->priority)->toBe(CompetitionPriority::High);

    $this->actingAs($admin)->put($url, [...$payload, 'priority' => 'urgent'])->assertSessionHasErrors('priority');
    expect(Competition::withoutBrandScope()->find($competition->id)->priority)->toBe(CompetitionPriority::High);
});
