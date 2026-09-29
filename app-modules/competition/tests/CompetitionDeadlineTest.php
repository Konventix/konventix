<?php

declare(strict_types=1);

use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;

it('saves must_finish_by from the competition form and leaves it null by default', function (): void {
    $brand = $this->withBrand();
    $discipline = Discipline::factory()->create();
    $competition = Competition::factory()->create(['discipline_id' => $discipline->id]);
    $eventId = competitionConsoleEvent($brand, 'SXLan 27', $competition->event_id);
    [, $admin] = competitionOperator();

    $payload = competitionAdminPayload($eventId, $discipline->id, [
        'slug' => $competition->slug,
        'mustFinishBy' => '2026-11-22T09:00:00+00:00',
    ]);

    $this->actingAs($admin)
        ->put('http://admin.tournaments.test/admin/competitions/'.$competition->id, $payload)
        ->assertSessionHasNoErrors();

    expect(Competition::withoutBrandScope()->find($competition->id)->must_finish_by?->toIso8601String())
        ->toBe('2026-11-22T09:00:00+00:00');

    $this->actingAs($admin)
        ->put('http://admin.tournaments.test/admin/competitions/'.$competition->id, [...$payload, 'mustFinishBy' => null])
        ->assertSessionHasNoErrors();

    expect(Competition::withoutBrandScope()->find($competition->id)->must_finish_by)->toBeNull();
});

it('refuses a deadline that is not a date', function (): void {
    $brand = $this->withBrand();
    $discipline = Discipline::factory()->create();
    $competition = Competition::factory()->create(['discipline_id' => $discipline->id]);
    $eventId = competitionConsoleEvent($brand, 'SXLan 27', $competition->event_id);
    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->put('http://admin.tournaments.test/admin/competitions/'.$competition->id, competitionAdminPayload($eventId, $discipline->id, [
            'slug' => $competition->slug,
            'mustFinishBy' => 'sunday morning',
        ]))
        ->assertSessionHasErrors('mustFinishBy');
});
