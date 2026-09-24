<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Login;
use Konventix\Identity\Listeners\RecordBrandMembership;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandMemberLookup;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0016: one account across the operator's brands; the per-brand
 * relationship is a membership row, written on first contact and never
 * duplicated.
 */
it('records a membership on first login under a brand', function (): void {
    Brand::factory()->withDomain('sxlan.test')->create();
    $user = User::factory()->create(['password' => 'secret-password-1']);

    $this->post('http://sxlan.test/login', [
        'email' => $user->email,
        'password' => 'secret-password-1',
    ]);

    $this->assertAuthenticated();

    expect(BrandMembership::withoutBrandScope()->where('user_id', $user->getKey())->count())
        ->toBe(1);
});

it('does not duplicate the membership on a second login', function (): void {
    Brand::factory()->withDomain('sxlan.test')->create();
    $user = User::factory()->create(['password' => 'secret-password-1']);

    foreach ([1, 2] as $attempt) {
        $this->post('http://sxlan.test/login', [
            'email' => $user->email,
            'password' => 'secret-password-1',
        ]);
        $this->post('http://sxlan.test/logout');
    }

    expect(BrandMembership::withoutBrandScope()->where('user_id', $user->getKey())->count())
        ->toBe(1);
});

it('records one membership per brand for the same account', function (): void {
    Brand::factory()->withDomain('first.test')->create();
    Brand::factory()->withDomain('second.test')->create();
    $user = User::factory()->create(['password' => 'secret-password-1']);

    foreach (['first.test', 'second.test'] as $host) {
        $this->post("http://{$host}/login", [
            'email' => $user->email,
            'password' => 'secret-password-1',
        ]);
        $this->post("http://{$host}/logout");
    }

    $memberships = BrandMembership::withoutBrandScope()
        ->where('user_id', $user->getKey())
        ->get();

    expect($memberships)->toHaveCount(2)
        ->and($memberships->pluck('brand_id')->unique())->toHaveCount(2);
});

it('keeps first_seen_at from the first contact', function (): void {
    $this->withBrand();

    $membership = BrandMembership::factory()->create(['first_seen_at' => now()->subDays(30)]);

    // A later firstOrCreate (what the listener does) must not touch it.
    BrandMembership::query()->firstOrCreate(
        ['user_id' => $membership->user_id, 'brand_id' => $membership->brand_id],
        ['first_seen_at' => now()],
    );

    expect($membership->fresh()->first_seen_at->isSameDay(now()->subDays(30)))->toBeTrue();
});

it('records the membership when built from another container, the way Octane\'s dispatcher builds listeners', function (): void {
    $user = User::factory()->create();

    // Octane constructs listeners from the worker's base application while
    // the request runs in a cloned sandbox holding the resolved brand. The
    // clone below is that base application: it never saw a brand (#142).
    app()->forgetScopedInstances();
    $base = clone app();
    $listener = $base->make(RecordBrandMembership::class);

    $this->withBrand();

    $listener->handle(new Login('web', $user, false));

    expect(BrandMembership::withoutBrandScope()->where('user_id', $user->getKey())->count())->toBe(1);
});

it('names every member of a brand and nobody else', function (): void {
    $a = Brand::factory()->create();
    $b = Brand::factory()->create();
    $first = User::factory()->create();
    $second = User::factory()->create();
    $elsewhere = User::factory()->create();

    BrandMembership::factory()->create(['user_id' => $second->getKey(), 'brand_id' => $a->getKey()]);
    BrandMembership::factory()->create(['user_id' => $first->getKey(), 'brand_id' => $a->getKey()]);
    BrandMembership::factory()->create(['user_id' => $elsewhere->getKey(), 'brand_id' => $b->getKey()]);

    $expected = [(string) $first->getKey(), (string) $second->getKey()];
    sort($expected);

    // A console run carries a different ambient brand, or none at all.
    $this->withBrand($b);

    expect(app(BrandMemberLookup::class)->userIdsOf($a->getKey()))->toBe($expected);
});

it('names only the members whose membership was written by the given moment', function (): void {
    $brand = Brand::factory()->create();
    $imported = User::factory()->create();
    $later = User::factory()->create();

    // `first_seen_at` is backdated on both, the way the Eventula import
    // writes it; only `created_at` tells the import from a later join.
    BrandMembership::factory()->create([
        'user_id' => $imported->getKey(),
        'brand_id' => $brand->getKey(),
        'first_seen_at' => now()->subYears(2),
        'created_at' => now()->subDays(2),
    ]);
    BrandMembership::factory()->create([
        'user_id' => $later->getKey(),
        'brand_id' => $brand->getKey(),
        'first_seen_at' => now()->subYears(2),
        'created_at' => now(),
    ]);

    $lookup = app(BrandMemberLookup::class);

    expect($lookup->userIdsOf($brand->getKey(), now()->subDay()))->toBe([(string) $imported->getKey()])
        ->and($lookup->userIdsOf($brand->getKey()))->toHaveCount(2);
});
