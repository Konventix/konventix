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
