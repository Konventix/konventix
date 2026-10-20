<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Identity\Queries\AccountsInScopeQuery;
use Konventix\Identity\Queries\MergeCandidatesQuery;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Fail closed (final review, 0.32.0): a person whose console scope is not
 * resolved reaches no account; a system actor reaches every one.
 */
it('reaches no account when the scope is unresolved', function (): void {
    $account = User::factory()->create();
    $actor = Actor::fromPrincipal(User::factory()->create());
    expect(app(ConsoleScope::class)->isResolved())->toBeFalse();

    expect((new AccountsInScopeQuery)->for($actor)->count())->toBe(0)
        ->and((new MergeCandidatesQuery)->for($actor, [(string) $account->getKey()])->count())->toBe(0);
});

it('lets a system actor reach every account', function (): void {
    $account = User::factory()->create();
    $system = Actor::system('identity:test');

    expect((new AccountsInScopeQuery)->for($system)->whereKey($account->getKey())->exists())->toBeTrue()
        ->and((new MergeCandidatesQuery)->for($system, [(string) $account->getKey()])->count())->toBe(1);
});
