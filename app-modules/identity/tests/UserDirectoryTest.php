<?php

declare(strict_types=1);

use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Users\UserDirectory;

it('hands the username out with the name and email', function (): void {
    $user = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.test', 'username' => 'ada']);

    expect(app(UserDirectory::class)->namesFor([$user->getKey()]))->toBe([
        (string) $user->getKey() => ['name' => 'Ada Lovelace', 'email' => 'ada@example.test', 'username' => 'ada'],
    ]);
});

it('keeps the brand reach when it hands the username out', function (): void {
    $brand = $this->withBrand();
    $member = User::factory()->create(['username' => 'inside']);
    $stranger = User::factory()->create(['username' => 'outside']);
    BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $member->getKey()]);

    $names = app(UserDirectory::class)->namesFor([$member->getKey(), $stranger->getKey()], [$brand->getKey()]);

    expect(array_keys($names))->toBe([(string) $member->getKey()])
        ->and($names[(string) $member->getKey()]['username'])->toBe('inside');
});

it('searches by name in name order, not by how well the name matches', function (): void {
    User::factory()->create(['name' => 'Zed Muller', 'email' => 'z@example.test', 'username' => 'zed']);
    User::factory()->create(['name' => 'Anna Mueller-Muller', 'email' => 'a@example.test', 'username' => 'anna']);
    User::factory()->create(['name' => 'Muller', 'email' => 'm@example.test', 'username' => 'mm']);

    $found = app(UserDirectory::class)->search('muller', null);

    expect(array_column($found, 'name'))->toBe(['Anna Mueller-Muller', 'Muller', 'Zed Muller'])
        ->and(array_column(app(UserDirectory::class)->search('@zed', null), 'username'))->toBe(['zed']);
});
