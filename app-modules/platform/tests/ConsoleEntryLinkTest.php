<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * #791: the brand site's account menu offers "Konsole" to exactly the people
 * `ConsoleScope` lets into the console of the current brand.
 */
function consoleEntryBrand(): array
{
    [$operator, $admin] = operatorWithAdmin();
    $brand = Brand::factory()->withDomain('entry-a.test')->create(['operator_id' => $operator->getKey(), 'slug' => 'entry-a']);

    return [$operator, $admin, $brand];
}

it('shares the console origin for a person with a console role in this brand', function (): void {
    [, , $brand] = consoleEntryBrand();
    $user = brandConsoleUser($brand);

    $this->actingAs($user)->get('http://entry-a.test/')
        ->assertInertia(fn (Assert $page) => $page->where('consoleUrl', 'http://admin.op.test'));
});

it('shares the console origin for an operator user', function (): void {
    [, $admin, $brand] = consoleEntryBrand();

    $this->actingAs($admin)->get('http://entry-a.test/')
        ->assertInertia(fn (Assert $page) => $page->where('consoleUrl', 'http://admin.op.test'));
});

it('shares null for a person whose role in this brand lacks the console capability', function (): void {
    [, , $brand] = consoleEntryBrand();
    $user = brandConsoleUser($brand, ['platform.view-brands']);

    $this->actingAs($user)->get('http://entry-a.test/')
        ->assertInertia(fn (Assert $page) => $page->where('consoleUrl', null));
});

it('shares null for a person whose console role is in another brand', function (): void {
    [$operator, , $brand] = consoleEntryBrand();
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'entry-b']);
    $user = brandConsoleUser($other);

    $this->actingAs($user)->get('http://entry-a.test/')
        ->assertInertia(fn (Assert $page) => $page->where('consoleUrl', null));
});

it('shares null for a signed-in person with no role at all and for a guest', function (): void {
    [, , $brand] = consoleEntryBrand();

    $this->actingAs(User::factory()->create())->get('http://entry-a.test/')
        ->assertInertia(fn (Assert $page) => $page->where('consoleUrl', null));

    auth()->logout();

    $this->get('http://entry-a.test/')->assertInertia(fn (Assert $page) => $page->where('consoleUrl', null));
});

it('shares null when the operator has no admin host', function (): void {
    [$operator, , $brand] = consoleEntryBrand();
    $operator->forceFill(['admin_host' => null])->save();

    $this->actingAs(brandConsoleUser($brand))->get('http://entry-a.test/')
        ->assertInertia(fn (Assert $page) => $page->where('consoleUrl', null));
});

it('asks the database for the entry once, not on every page', function (): void {
    [, , $brand] = consoleEntryBrand();
    $user = brandConsoleUser($brand);

    $this->actingAs($user)->get('http://entry-a.test/');

    DB::enableQueryLog();
    $this->actingAs($user)->get('http://entry-a.test/')
        ->assertInertia(fn (Assert $page) => $page->where('consoleUrl', 'http://admin.op.test'));

    $roleQueries = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'role_has_permissions'));
    expect($roleQueries)->toHaveCount(0);
});
