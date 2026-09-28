<?php

declare(strict_types=1);

use Konventix\Platform\Actions\UpdateBrandModules;
use Konventix\Platform\Models\Role;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\Team;

/**
 * The console's front door for Staffing (design §4, ADR-0029): the two
 * default roles a brand gets on activation, the event chooser, and the two
 * refusals every console screen owes — 404 outside the scope or with the
 * module off, 403 without the capability.
 */
it('materialises Staffing Lead and Helper with console entry when the module is switched on', function (): void {
    $brand = $this->withBrand();

    app(UpdateBrandModules::class)->handle($brand, ['staffing' => true]);

    $lead = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'staffing.lead')->firstOrFail();
    $helper = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'staffing.helper')->firstOrFail();
    expect($lead->permissions->pluck('name')->sort()->values()->all())->toBe(collect([...array_map(fn ($c) => $c->value, Permission::cases()), 'platform.access-admin'])->sort()->values()->all())
        ->and($helper->permissions->pluck('name')->sort()->values()->all())->toBe(['platform.access-admin', 'staffing.claim-own-shifts', 'staffing.view-roster']);
});

it('lists the scope\'s events with team and shift counts, 404s when the module is off', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    Team::factory()->forEvent($summary->event_id)->create();

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/staffing")->assertNotFound();

    $this->activateModule('staffing', $brand);
    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/staffing")
        ->assertInertia(fn ($page) => $page->component('admin/staffing/Index')->where('events.0.eventId', $summary->event_id)->where('events.0.teams', 1));
});

it('403s without the capability', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator, $admin] = staffingConsoleOperator($brand, ['platform.access-admin']);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/staffing")->assertForbidden();
});
