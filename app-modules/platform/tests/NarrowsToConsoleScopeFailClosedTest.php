<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Concerns\NarrowsToConsoleScope;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Fail closed (final review, 0.32.0): the seven copies of
 * `NarrowsToConsoleScope` hand a person with an unresolved scope nothing and
 * a system actor what it asked for.
 */
dataset('narrowsToConsoleScopeTraits', [
    'platform' => [NarrowsToConsoleScope::class],
    'event' => [Konventix\Event\Concerns\NarrowsToConsoleScope::class],
    'admission' => [Konventix\Admission\Concerns\NarrowsToConsoleScope::class],
    'competition' => [Konventix\Competition\Concerns\NarrowsToConsoleScope::class],
    'registration' => [Konventix\Registration\Concerns\NarrowsToConsoleScope::class],
    'resources' => [Konventix\Resources\Concerns\NarrowsToConsoleScope::class],
    'staffing' => [Konventix\Staffing\Concerns\NarrowsToConsoleScope::class],
]);

function narrowsToConsoleScopeProbe(string $trait): object
{
    return eval("return new class { use \\{$trait}; public function call(string \$method, mixed ...\$args): mixed { return \$this->\$method(...\$args); } };");
}

it('reads nothing for a person with an unresolved scope and everything for a system actor', function (string $trait): void {
    $probe = narrowsToConsoleScopeProbe($trait);
    $person = Actor::fromPrincipal(User::factory()->create());
    $system = Actor::system('platform:test');
    expect(app(ConsoleScope::class)->isResolved())->toBeFalse();

    expect($probe->call('withinScope', $person, ['a', 'b']))->toBe([])
        ->and($probe->call('withinScope', $system, ['a', 'b']))->toBe(['a', 'b']);

    if ((new ReflectionClass($probe))->hasMethod('brandsToRead')) {
        expect($probe->call('brandsToRead', $person, []))->toBe([])
            ->and($probe->call('brandsToRead', $system, []))->toBeNull();
    }
})->with('narrowsToConsoleScopeTraits');
