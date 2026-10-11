<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Actions\SaveCompetitionPrizes;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionPrize;
use Konventix\Platform\Data\SponsorChoiceData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * Competition › Prizes (competition sponsors and prizes design §4): a section
 * of the competition editor, one save for the whole ordered list under
 * `competition.manage-competitions`, the sponsor select fed by Platform's
 * `SponsorDisplay` for the competition's brand.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

/** @return list<string> */
function competitionConsolePlacements(Competition $competition): array
{
    return CompetitionPrize::withoutBrandScope()->where('competition_id', $competition->id)->orderBy('position')->pluck('placement')->all();
}

it('hands the editor the prizes in order, the brand\'s sponsor choices and its pictures', function (): void {
    $brand = $this->withBrand();
    $competition = Competition::factory()->create();
    $picture = competitionPrizePicture($brand);
    $sponsorId = (string) Str::ulid();
    competitionFakeSponsorDisplay(choices: [new SponsorChoiceData(id: $sponsorId, name: 'Hexatech', active: true)]);
    app(SaveCompetitionPrizes::class)->handle($competition, competitionPrizes(
        ['placement' => '1. Platz', 'imageMediaId' => $picture, 'sponsorId' => $sponsorId],
        ['placement' => 'Platz 2–4'],
    ));
    [$operator, $admin] = competitionOperator();

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/competitions/{$competition->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('prizes.brandId', $brand->getKey())
            ->where('prizes.prizes.0.placement', '1. Platz')
            ->where('prizes.prizes.0.imageMediaId', $picture)
            ->where('prizes.prizes.0.sponsorId', $sponsorId)
            ->where('prizes.prizes.1.placement', 'Platz 2–4')
            ->where('prizes.sponsors.0.name', 'Hexatech')
            ->where('prizes.media.0.id', $picture));
});

it('offers no sponsor where Sponsoring is off for the brand', function (): void {
    $this->withBrand();
    $competition = Competition::factory()->create();
    [$operator, $admin] = competitionOperator();

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/competitions/{$competition->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('prizes.sponsors', 0)->has('prizes.prizes', 0));
});

it('saves the list through the console', function (): void {
    $this->withBrand();
    $competition = Competition::factory()->create();
    [$operator, $admin] = competitionOperator();

    $this->actingAs($admin)->put("http://{$operator->admin_host}/admin/competitions/{$competition->id}/prizes", ['prizes' => [
        ['placement' => '1. Platz', 'prize' => '50 € Gutschein', 'description' => null, 'imageMediaId' => null, 'sponsorId' => null],
        ['placement' => 'Bester Headshot', 'prize' => 'Headset', 'description' => 'Von der Orga.', 'imageMediaId' => null, 'sponsorId' => null],
    ]])->assertSessionHasNoErrors()->assertRedirect();

    expect(competitionConsolePlacements($competition))->toBe(['1. Platz', 'Bester Headshot']);
});

it('answers malformed bodies with field errors and other operators\' competitions with 404', function (): void {
    $brand = $this->withBrand();
    $competition = Competition::factory()->create();
    $foreignOperator = Operator::factory()->create(['admin_host' => 'admin.prizes-foreign.test']);
    $foreignBrand = Brand::factory()->create(['operator_id' => $foreignOperator->getKey(), 'slug' => 'cmp-prizes-foreign']);
    $this->withBrand($foreignBrand);
    $foreign = Competition::factory()->create();
    $this->withBrand($brand);
    [$operator, $admin] = competitionOperator();
    $url = "http://{$operator->admin_host}/admin/competitions/{$competition->id}/prizes";
    $row = ['placement' => '1. Platz', 'prize' => 'Gutschein', 'description' => null, 'imageMediaId' => null, 'sponsorId' => null];

    $this->actingAs($admin)->from($url)->put($url, ['prizes' => ['first' => $row]])->assertSessionHasErrors('prizes');
    $this->actingAs($admin)->from($url)->put($url, ['prizes' => array_fill(0, 31, $row)])->assertSessionHasErrors('prizes');
    $this->actingAs($admin)->from($url)->put($url, ['prizes' => [[...$row, 'placement' => str_repeat('x', 61)]]])->assertSessionHasErrors('prizes.0.placement');
    $this->actingAs($admin)->from($url)->put($url, [])->assertSessionHasErrors('prizes');
    $this->actingAs($admin)->put("http://{$operator->admin_host}/admin/competitions/{$foreign->id}/prizes", ['prizes' => [$row]])->assertNotFound();
    $this->actingAs($admin)->put("http://{$operator->admin_host}/admin/competitions/".Str::ulid().'/prizes', ['prizes' => [$row]])->assertNotFound();

    expect(competitionConsolePlacements($competition))->toBe([])
        ->and(competitionConsolePlacements($foreign))->toBe([]);
});

it('refuses a viewer and a brand with Competition off', function (): void {
    $brand = $this->withBrand();
    $competition = Competition::factory()->create();
    [$operator, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);
    $url = "http://{$operator->admin_host}/admin/competitions/{$competition->id}/prizes";
    $body = ['prizes' => [['placement' => '1. Platz', 'prize' => 'Gutschein', 'description' => null, 'imageMediaId' => null, 'sponsorId' => null]]];

    $this->actingAs($viewer)->put($url, $body)->assertForbidden();

    [, $admin] = competitionOperator();
    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('competition'));
    $this->actingAs($admin)->put($url, $body)->assertNotFound();

    expect(competitionConsolePlacements($competition))->toBe([]);
});
