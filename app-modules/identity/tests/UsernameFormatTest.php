<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\UsernameGenerator;

/**
 * The handle format since 2026-10-14: letters of either case, digits and
 * `-`, `_`, `.` inside, 3-32 characters, a letter or digit at both ends and
 * never two of `-_.` in a row.
 */
it('accepts handles with capitals, underscores and dots', function (string $username): void {
    expect(preg_match(UsernameGenerator::FORMAT, $username))->toBe(1);
})->with(['ada', 'Ada_Lovelace', 'M.Kohn', 'NJ-sx', 'xX_Gamer_Xx', 'a1b', str_repeat('a', 32)]);

it('refuses handles outside the format', function (string $username): void {
    expect(preg_match(UsernameGenerator::FORMAT, $username))->toBe(0);
})->with([
    'too short' => ['ab'],
    'too long' => [str_repeat('a', 33)],
    'leading underscore' => ['_ada'],
    'trailing dot' => ['ada.'],
    'two dots' => ['a..b'],
    'mixed specials in a row' => ['a_-b'],
    'space' => ['Ada Lovelace'],
    'at sign' => ['ada@home'],
    'umlaut' => ['äda'],
    'slash' => ['a/b'],
]);

it('lets a member choose a handle with capitals, underscores and dots', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $this->actingAs($user)->patch('/settings/profile', [
        'name' => $user->name,
        'email' => $user->email,
        'username' => 'Ada_Love.lace',
        'visibility' => 'internal',
        'timezone' => 'Europe/Berlin',
    ])->assertValid(['username']);

    expect($user->fresh()->username)->toBe('Ada_Love.lace');
});
