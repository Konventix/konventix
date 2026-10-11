<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Models\Team;

/**
 * The console's team writes (#130, design §4.2): create, edit, delete, and
 * the refusal to delete a team that still has shifts.
 */
it('creates, updates and deletes a team', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $base = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/teams";

    $this->actingAs($admin)->post($base, ['name' => 'Entrance', 'area' => 'front', 'requiresApproval' => true])
        ->assertRedirect()->assertSessionHasNoErrors();
    $team = Team::withoutBrandScope()->where('event_id', $summary->event_id)->sole();
    expect($team->brand_id)->toBe($brand->getKey())
        ->and($team->name)->toBe('Entrance')
        ->and($team->area)->toBe('front')
        ->and($team->requires_approval)->toBeTrue();

    $this->actingAs($admin)->put("{$base}/{$team->id}", ['name' => 'Door', 'area' => null, 'requiresApproval' => false])
        ->assertRedirect()->assertSessionHasNoErrors();
    $team->refresh();
    expect($team->name)->toBe('Door')
        ->and($team->area)->toBeNull()
        ->and($team->requires_approval)->toBeFalse();

    $this->actingAs($admin)->delete("{$base}/{$team->id}")->assertRedirect()->assertSessionHasNoErrors();
    expect(Team::withoutBrandScope()->whereKey($team->id)->exists())->toBeFalse();
});

it('validates the team input', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/teams", ['name' => '', 'area' => str_repeat('x', 41)])
        ->assertSessionHasErrors(['name', 'area']);
    expect(Team::withoutBrandScope()->count())->toBe(0);
});

it('answers a duplicate team name with an error on name', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    app(CreateTeam::class)->handle($summary, 'Entrance', null, false);

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/teams", ['name' => 'Entrance', 'area' => null, 'requiresApproval' => false])
        ->assertSessionHasErrors('name');
    expect(Team::withoutBrandScope()->count())->toBe(1);
});

it('refuses to delete a team that still has shifts', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));

    $this->actingAs($admin)->delete("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/teams/{$team->id}")
        ->assertSessionHasErrors('team');
    expect(Team::withoutBrandScope()->whereKey($team->id)->exists())->toBeTrue();
});

it('404s for a team of another event of the same brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $other = staffingSummary();
    $team = app(CreateTeam::class)->handle($other, 'Entrance', null, false);

    $this->actingAs($admin)->put("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/teams/{$team->id}", ['name' => 'Door', 'requiresApproval' => false])
        ->assertNotFound();
    $this->actingAs($admin)->delete("http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/teams/{$team->id}")
        ->assertNotFound();
    expect($team->refresh()->name)->toBe('Entrance');
});

it('404s the teams page for an event outside the console scope or with the module off', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    $url = "http://{$operator->admin_host}/admin/events/{$summary->event_id}/staffing/teams";

    $this->actingAs($admin)->get($url)->assertNotFound();

    $this->activateModule('staffing', $brand);
    $this->actingAs($admin)->get($url)->assertOk();
    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/events/".(string) Str::ulid().'/staffing/teams')->assertNotFound();
});
