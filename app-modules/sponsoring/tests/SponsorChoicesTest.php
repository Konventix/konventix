<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * The block editors' sponsor list: the composer's context carries media and
 * events only, so the editors ask Sponsoring's console for the page brand's
 * sponsors. Whoever composes pages may ask, as may whoever manages sponsors;
 * the scope decides which brands answer.
 */
it('lists the brand\'s sponsors by name to a page editor', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    Sponsor::factory()->create(['name' => 'Zulu']);
    Sponsor::factory()->inactive()->create(['name' => 'Alpha']);
    [$operator, $editor] = sponsoringConsoleOperator($brand, ['platform.access-admin', 'platform.manage-static-pages']);

    $this->actingAs($editor)
        ->getJson("http://{$operator->admin_host}/admin/sponsors/choices?brand={$brand->getKey()}")
        ->assertOk()
        ->assertJsonCount(2)
        ->assertJsonPath('0.name', 'Alpha')
        ->assertJsonPath('0.active', false)
        ->assertJsonPath('1.name', 'Zulu');
});

it('answers an empty list for no brand, a brand it does not serve or Sponsoring off, and 403 to anyone else', function (): void {
    $brand = $this->withBrand();
    Sponsor::factory()->create();
    [$operator, $admin] = sponsoringConsoleOperator($brand);
    $stranger = brandConsoleUser($brand, ['platform.access-admin']);
    $base = "http://{$operator->admin_host}/admin/sponsors/choices";

    $this->actingAs($admin)->getJson("{$base}?brand={$brand->getKey()}")->assertOk()->assertExactJson([]);

    $this->activateModule('sponsoring', $brand);

    $this->actingAs($admin)->getJson($base)->assertOk()->assertExactJson([]);
    $this->actingAs($admin)->getJson("{$base}?brand=".Str::ulid())->assertOk()->assertExactJson([]);
    $this->actingAs($stranger)->getJson("{$base}?brand={$brand->getKey()}")->assertForbidden();
});

it('lists to a user who only manages sponsors, and answers nothing for another operator\'s brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    Sponsor::factory()->create(['name' => 'Mine']);
    [$operator, $manager] = sponsoringConsoleOperator($brand, ['platform.access-admin', 'sponsoring.manage-sponsors']);

    $this->actingAs($manager)
        ->getJson("http://{$operator->admin_host}/admin/sponsors/choices?brand={$brand->getKey()}")
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.name', 'Mine');

    // A real brand of another operator, with Sponsoring on and a sponsor.
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'spo-choices-foreign']);
    $this->withBrand($foreign);
    $this->activateModule('sponsoring', $foreign);
    Sponsor::factory()->create(['name' => 'Theirs']);
    $this->withBrand($brand);

    $this->actingAs($manager)
        ->getJson("http://{$operator->admin_host}/admin/sponsors/choices?brand={$foreign->getKey()}")
        ->assertOk()
        ->assertExactJson([]);
});
