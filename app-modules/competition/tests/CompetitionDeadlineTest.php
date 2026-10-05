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

it('refuses a deadline that is not after the start, on edit and on create (#375)', function (): void {
    $brand = $this->withBrand();
    $discipline = Discipline::factory()->create();
    $competition = Competition::factory()->create(['discipline_id' => $discipline->id]);
    $eventId = competitionConsoleEvent($brand, 'SXLan 27', $competition->event_id);
    [, $admin] = competitionOperator();
    $url = 'http://admin.tournaments.test/admin/competitions';

    $payload = competitionAdminPayload($eventId, $discipline->id, [
        'slug' => $competition->slug,
        'startsAt' => '2026-11-21T18:00:00+00:00',
    ]);

    foreach (['2026-11-21T17:00:00+00:00', '2026-11-21T18:00:00+00:00'] as $deadline) {
        $this->actingAs($admin)
            ->put("{$url}/{$competition->id}", [...$payload, 'mustFinishBy' => $deadline])
            ->assertSessionHasErrors('mustFinishBy');

        $this->actingAs($admin)
            ->post($url, [...$payload, 'brand_id' => $brand->getKey(), 'slug' => 'brand-new-cup', 'mustFinishBy' => $deadline])
            ->assertSessionHasErrors('mustFinishBy');
    }

    expect(Competition::withoutBrandScope()->find($competition->id)->must_finish_by)->toBeNull()
        ->and(Competition::withoutBrandScope()->where('slug', 'brand-new-cup')->exists())->toBeFalse();

    // After the start is fine, and so is a deadline without a start.
    $this->actingAs($admin)
        ->put("{$url}/{$competition->id}", [...$payload, 'mustFinishBy' => '2026-11-21T18:01:00+00:00'])
        ->assertSessionHasNoErrors();
    $this->actingAs($admin)
        ->put("{$url}/{$competition->id}", [...$payload, 'startsAt' => null, 'mustFinishBy' => '2026-11-21T09:00:00+00:00'])
        ->assertSessionHasNoErrors();
});
