<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Models\Brand;
use Konventix\Sponsoring\Actions\CreateSponsor;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * The console's Sponsors screens (event sponsors design §4 "Sponsors",
 * ADR-0029, #163): 404 outside the scope or with the module off, 403 without
 * `sponsoring.manage-sponsors`, and every read and write held to the brands
 * this console user may see. Rows are created before the first admin-host
 * request, which resolves no brand (.ai/rules/tests.md).
 */
beforeEach(function (): void {
    Storage::fake('media');
});

it('answers 404 while no brand in scope runs Sponsoring and 403 without the capability', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = sponsoringConsoleOperator($brand);
    // A second account without the capability: a brand role, so it does not
    // collide with the operator role the helper just created.
    $stranger = brandConsoleUser($brand, ['platform.access-admin']);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/sponsors")->assertNotFound();

    $this->activateModule('sponsoring', $brand);

    $this->actingAs($stranger)->get("http://{$operator->admin_host}/admin/sponsors")->assertForbidden();
    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/sponsors")->assertOk();
});

it('lists the scope\'s sponsors by name with how many events chose each', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $chosen = Sponsor::factory()->create(['name' => 'Alpha']);
    Sponsor::factory()->inactive()->create(['name' => 'Beta']);

    foreach ([(string) Str::ulid(), (string) Str::ulid()] as $eventId) {
        (new EventSponsor(['event_id' => $eventId, 'sponsor_id' => $chosen->getKey(), 'position' => 0]))->save();
    }

    [$operator, $admin] = sponsoringConsoleOperator($brand);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/sponsors")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/sponsors/Index')
            ->has('sponsors.data', 2)
            // Derivation: default sort is name ascending.
            ->where('sponsors.data.0.name', 'Alpha')
            ->where('sponsors.data.0.eventCount', 2)
            ->where('sponsors.data.1.name', 'Beta')
            ->where('sponsors.data.1.active', false)
            ->where('sponsors.data.1.eventCount', 0)
            ->where('brands.0.id', $brand->getKey()));

    // Derivation: Alpha is active, Beta inactive; the status filter keeps one each.
    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/sponsors?status=inactive")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('sponsors.data', 1)
            ->where('sponsors.data.0.name', 'Beta'));
    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/sponsors?status=active")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('sponsors.data', 1)
            ->where('sponsors.data.0.name', 'Alpha'));
});

it('treats % and _ in the search term literally', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    Sponsor::factory()->create(['name' => 'Alpha']);
    Sponsor::factory()->create(['name' => '100% Cotton']);
    [$operator, $admin] = sponsoringConsoleOperator($brand);

    // Derivation: unescaped, "%" matches every name; escaped, only the one containing a percent sign.
    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/sponsors?search=%25")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('sponsors.data', 1)
            ->where('sponsors.data.0.name', '100% Cotton'));
});

it('shows a brand user only the brand they work in and 404s the other brand\'s sponsor (#163)', function (): void {
    $home = $this->withBrand();
    $other = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'spo-console-other']);
    $this->activateModule('sponsoring', $home);
    $this->activateModule('sponsoring', $other);
    Sponsor::factory()->create(['name' => 'Home sponsor']);

    $this->withBrand($other);
    $foreign = Sponsor::factory()->create(['name' => 'Other sponsor']);
    $this->withBrand($home);

    [$operator] = sponsoringConsoleOperator($home);
    $user = brandConsoleUser($home, ['platform.access-admin', 'sponsoring.manage-sponsors']);

    $this->actingAs($user)->get("http://{$operator->admin_host}/admin/sponsors")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('sponsors.data', 1)
            ->where('sponsors.data.0.name', 'Home sponsor'));

    $this->actingAs($user)->get("http://{$operator->admin_host}/admin/sponsors/{$foreign->id}/edit")->assertNotFound();

    $this->actingAs($user)
        ->from("http://{$operator->admin_host}/admin/sponsors/create")
        ->post("http://{$operator->admin_host}/admin/sponsors", ['brand_id' => $other->getKey(), 'name' => 'Leak'])
        ->assertSessionHasErrors('brand_id');

    // Derivation: only the pre-existing foreign sponsor exists for $other; nothing was created for either brand.
    // A raw table read: `withoutBrandScope()` narrows itself to a brand user's own brands.
    expect(DB::table('sponsors')->where('brand_id', $other->getKey())->count())->toBe(1)
        ->and(DB::table('sponsors')->where('name', 'Leak')->exists())->toBeFalse();
});

it('answers 403 on every write and the create form without the capability', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $sponsor = Sponsor::factory()->create();
    [$operator] = sponsoringConsoleOperator($brand);
    $stranger = brandConsoleUser($brand, ['platform.access-admin']);
    $base = "http://{$operator->admin_host}/admin/sponsors";

    $this->actingAs($stranger)->get("{$base}/create")->assertForbidden();
    $this->actingAs($stranger)->post($base, ['brand_id' => $brand->getKey(), 'name' => 'X'])->assertForbidden();
    $this->actingAs($stranger)->put("{$base}/{$sponsor->id}", ['name' => 'X'])->assertForbidden();
    $this->actingAs($stranger)->delete("{$base}/{$sponsor->id}")->assertForbidden();

    expect(Sponsor::withoutBrandScope()->count())->toBe(1)
        ->and($sponsor->fresh()->name)->toBe($sponsor->name);
});

it('404s a write on another brand\'s sponsor and leaves the row untouched', function (): void {
    $home = $this->withBrand();
    $other = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'spo-console-other-w']);
    $this->activateModule('sponsoring', $home);
    $this->activateModule('sponsoring', $other);
    $this->withBrand($other);
    $foreign = Sponsor::factory()->create(['name' => 'Other sponsor']);
    $this->withBrand($home);

    [$operator] = sponsoringConsoleOperator($home);
    $user = brandConsoleUser($home, ['platform.access-admin', 'sponsoring.manage-sponsors']);
    $base = "http://{$operator->admin_host}/admin/sponsors/{$foreign->id}";

    $this->actingAs($user)->put($base, ['name' => 'Hijacked'])->assertNotFound();
    $this->actingAs($user)->delete($base)->assertNotFound();

    expect(DB::table('sponsors')->where('id', $foreign->id)->value('name'))->toBe('Other sponsor');
});

it('404s a store into a brand whose module is off and creates nothing', function (): void {
    $brand = $this->withBrand();
    $off = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'spo-console-off']);
    $this->activateModule('sponsoring', $brand);
    $logo = sponsoringLogo($off);
    [$operator, $admin] = sponsoringConsoleOperator($brand);

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/sponsors", [
        'brand_id' => $off->getKey(),
        'name' => 'Nope',
        'url' => 'https://nope.example',
        'logoMediaId' => $logo,
        'active' => true,
    ])->assertNotFound();

    expect(Sponsor::withoutBrandScope()->count())->toBe(0);
});

it('reports a portrait logo as an error on logoMediaId', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $portrait = sponsoringLogo($brand, 100, 300);
    [$operator, $admin] = sponsoringConsoleOperator($brand);

    $this->actingAs($admin)
        ->from("http://{$operator->admin_host}/admin/sponsors/create")
        ->post("http://{$operator->admin_host}/admin/sponsors", [
            'brand_id' => $brand->getKey(),
            'name' => 'Tall',
            'url' => 'https://tall.example',
            'logoMediaId' => $portrait,
            'active' => true,
        ])->assertSessionHasErrors('logoMediaId');

    expect(Sponsor::withoutBrandScope()->count())->toBe(0);
});

it('opens the create form on a brand of the scope, with that brand\'s images', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $logo = sponsoringLogo($brand);
    [$operator, $admin] = sponsoringConsoleOperator($brand);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/sponsors/create")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/sponsors/Edit')
            ->where('sponsor', null)
            ->where('brand.id', $brand->getKey())
            ->where('media.0.id', $logo));
});

it('creates a sponsor and lands on its edit page', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $logo = sponsoringLogo($brand);
    [$operator, $admin] = sponsoringConsoleOperator($brand);

    $response = $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/sponsors", [
        'brand_id' => $brand->getKey(),
        'name' => 'Hexatech',
        'url' => 'https://hexatech.example',
        'logoMediaId' => $logo,
        'logoDarkMediaId' => null,
        'description' => 'Switches for the LAN.',
        'active' => true,
    ]);

    $sponsor = Sponsor::withoutBrandScope()->firstOrFail();

    $response->assertSessionHas('inertia.flash_data.toast.message', 'Sponsor created.');

    expect($response->headers->get('Location'))->toEndWith("/admin/sponsors/{$sponsor->id}/edit")
        ->and($sponsor->brand_id)->toBe($brand->getKey())
        ->and($sponsor->name)->toBe('Hexatech');
});

it('shows the edit form with the rendered description and saves changes', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $logo = sponsoringLogo($brand);
    $sponsor = app(CreateSponsor::class)->handle((string) $brand->getKey(), sponsoringInput($logo, ['description' => '**Bold** partner']));
    [$operator, $admin] = sponsoringConsoleOperator($brand);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/sponsors/{$sponsor->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/sponsors/Edit')
            ->where('sponsor.id', $sponsor->id)
            ->where('sponsor.logoMediaId', $logo)
            ->where('sponsor.descriptionHtml', "<p><strong>Bold</strong> partner</p>\n")
            ->where('sponsor.eventCount', 0));

    $this->actingAs($admin)->put("http://{$operator->admin_host}/admin/sponsors/{$sponsor->id}", [
        'name' => 'Hexatech GmbH',
        'url' => 'https://hexatech.example/lan',
        'logoMediaId' => $logo,
        'logoDarkMediaId' => null,
        'description' => null,
        'active' => false,
    ])->assertRedirect();

    $sponsor->refresh();

    expect($sponsor->name)->toBe('Hexatech GmbH')
        ->and($sponsor->active)->toBeFalse()
        ->and($sponsor->description)->toBeNull();
});

it('refuses to delete a chosen sponsor with a form error, and deletes a free one', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $chosen = Sponsor::factory()->create();
    (new EventSponsor(['event_id' => (string) Str::ulid(), 'sponsor_id' => $chosen->getKey(), 'position' => 0]))->save();
    $free = Sponsor::factory()->create();
    [$operator, $admin] = sponsoringConsoleOperator($brand);

    $this->actingAs($admin)
        ->from("http://{$operator->admin_host}/admin/sponsors/{$chosen->id}/edit")
        ->delete("http://{$operator->admin_host}/admin/sponsors/{$chosen->id}")
        ->assertSessionHasErrors('sponsor');

    $this->actingAs($admin)->delete("http://{$operator->admin_host}/admin/sponsors/{$free->id}")->assertRedirect();

    expect(Sponsor::withoutBrandScope()->whereKey($chosen->id)->exists())->toBeTrue()
        ->and(Sponsor::withoutBrandScope()->whereKey($free->id)->exists())->toBeFalse();
});
