<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Models\Competition;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Sponsoring\Actions\SyncCompetitionSponsors;
use Konventix\Sponsoring\Models\CompetitionSponsor;
use Konventix\Sponsoring\Models\CompetitionSummary;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * Competition › Sponsors (competition sponsors and prizes design §4): a copy
 * of Event › Sponsors — the brand's sponsors, the competition's pick in
 * order, one save — under `sponsoring.select-event-sponsors`, reached from
 * the competition editor through the `competition.admin.edit` slot.
 */
it('404s with the module off or for a competition it never heard of, and 403s without the capability', function (): void {
    $brand = $this->withBrand();
    $competitionId = sponsoringCompetition($brand, sponsoringEvent($brand));
    [$operator, $admin] = sponsoringConsoleOperator($brand);
    $stranger = brandConsoleUser($brand, ['platform.access-admin']);
    $url = "http://{$operator->admin_host}/admin/competitions/{$competitionId}/sponsors";

    $this->actingAs($admin)->get($url)->assertNotFound();

    $this->activateModule('sponsoring', $brand);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/competitions/".Str::ulid().'/sponsors')->assertNotFound();
    $this->actingAs($stranger)->get($url)->assertForbidden();
    $this->actingAs($admin)->get($url)->assertOk();
});

it('lists the chosen sponsors in order, the brand\'s others by name, and the event it runs at', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $competitionId = sponsoringCompetition($brand, sponsoringEvent($brand, name: 'Wintercon'), 'Night Cup');
    $zulu = Sponsor::factory()->create(['name' => 'Zulu']);
    $alpha = Sponsor::factory()->inactive()->create(['name' => 'Alpha']);
    Sponsor::factory()->create(['name' => 'Mike']);
    app(SyncCompetitionSponsors::class)->handle(CompetitionSummary::query()->where('competition_id', $competitionId)->firstOrFail(), [$zulu->id, $alpha->id]);
    [$operator, $admin] = sponsoringConsoleOperator($brand);

    // Derivation: sponsoringEvent() runs until 2026-11-22 17:00Z.
    $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00:00', 'UTC'));

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/competitions/{$competitionId}/sponsors")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/sponsors/CompetitionSponsors')
            ->where('page.competitionId', $competitionId)
            ->where('page.competitionName', 'Night Cup')
            ->where('page.eventName', 'Wintercon')
            ->where('page.hasEnded', false)
            ->where('page.cancelled', false)
            ->where('page.selected.0.name', 'Zulu')
            ->where('page.selected.1.name', 'Alpha')
            ->has('page.available', 1)
            ->where('page.available.0.name', 'Mike'));
});

it('saves the submitted order and refuses a duplicate or another brand\'s sponsor', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $competitionId = sponsoringCompetition($brand, sponsoringEvent($brand));
    [$a, $b] = Sponsor::factory()->count(2)->create()->all();

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'spo-competition-page-other']);
    $this->withBrand($other);
    $foreign = Sponsor::factory()->create();
    $this->withBrand($brand);

    [$operator, $admin] = sponsoringConsoleOperator($brand);
    $url = "http://{$operator->admin_host}/admin/competitions/{$competitionId}/sponsors";
    $order = fn (): array => CompetitionSponsor::withoutBrandScope()->where('competition_id', $competitionId)->orderBy('position')->pluck('sponsor_id')->all();

    $this->actingAs($admin)->put($url, ['sponsorIds' => [$b->id, $a->id]])->assertRedirect();
    expect($order())->toBe([$b->id, $a->id]);

    $this->actingAs($admin)->from($url)->put($url, ['sponsorIds' => [$a->id, $a->id]])->assertSessionHasErrors('sponsorIds.1');
    $this->actingAs($admin)->from($url)->put($url, ['sponsorIds' => [$foreign->id]])->assertSessionHasErrors('sponsorIds');
    $this->actingAs($admin)->from($url)->put($url, ['sponsorIds' => ['x' => $a->id]])->assertSessionHasErrors('sponsorIds');

    expect($order())->toBe([$b->id, $a->id]);
});

it('links the competition editor to the page with the module on and the capability held, and not otherwise', function (): void {
    $brand = $this->withBrand();
    $competition = Competition::factory()->create();
    sponsoringCompetition($brand, $competition->event_id, $competition->name, competitionId: $competition->id);
    [$operator, $admin] = competitionOperator([
        'platform.access-admin',
        'competition.view-competitions',
        'competition.manage-competitions',
        'sponsoring.select-event-sponsors',
    ]);
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);
    $url = "http://{$operator->admin_host}/admin/competitions/{$competition->id}/edit";

    $this->actingAs($admin)->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('slots', []));

    $this->activateModule('sponsoring', $brand);
    $this->app->forgetScopedInstances();

    $this->actingAs($admin)->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('slots.0.component', 'sponsoring/admin/CompetitionSponsorsLink')
            ->where('slots.0.props.url', "/admin/competitions/{$competition->id}/sponsors")
            ->where('slots.0.props.count', 0));

    $this->app->forgetScopedInstances();

    $this->actingAs($viewer)->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('slots.0.props.url', null));
});

it('answers 404 for another operator\'s competition, on read and on save', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $competitionId = sponsoringCompetition($brand, sponsoringEvent($brand));

    $foreignOperator = Operator::factory()->create();
    $foreignBrand = Brand::factory()->create(['operator_id' => $foreignOperator->id, 'slug' => 'spo-competition-foreign-operator']);
    $this->withBrand($foreignBrand);
    $this->activateModule('sponsoring', $foreignBrand);
    $this->withBrand($brand);

    [$operator, $admin] = sponsoringConsoleOperator($foreignBrand, host: 'admin.sponsoring-foreign.test');
    $url = "http://{$operator->admin_host}/admin/competitions/{$competitionId}/sponsors";

    $this->actingAs($admin)->get($url)->assertNotFound();
    $this->actingAs($admin)->put($url, ['sponsorIds' => []])->assertNotFound();
});
