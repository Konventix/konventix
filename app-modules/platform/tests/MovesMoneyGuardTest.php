<?php

declare(strict_types=1);

use Konventix\Extensibility\Models\ApiToken;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\ChecksMoneyLimit;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Authorization\MovesMoney;

/**
 * #743: an Action that moves money is closed to an API token by default; only
 * one that applies the token's limit itself (`ChecksMoneyLimit`) is open.
 * Capability `AuthenticatedOrToken` lets a token in, so these stubs isolate
 * the marker from any role.
 */
final class MovesMoneyStubAction implements AuthorizingAction, MovesMoney
{
    public static function capability(): BackedEnum
    {
        return Capability::AuthenticatedOrToken;
    }

    public function handle(): string
    {
        return 'moved';
    }
}

final class ChecksMoneyLimitStubAction implements AuthorizingAction, ChecksMoneyLimit
{
    public static function capability(): BackedEnum
    {
        return Capability::AuthenticatedOrToken;
    }

    public function handle(): string
    {
        return 'checked';
    }
}

it('refuses a token a money-moving Action that does not check the limit itself', function (): void {
    $dispatcher = app(ActionDispatcher::class)->as(Actor::fromPrincipal(ApiToken::factory()->create()));

    expect($dispatcher->can(MovesMoneyStubAction::class))->toBeFalse()
        ->and(fn () => $dispatcher->dispatch(MovesMoneyStubAction::class))->toThrow(AuthorizationDenied::class);
});

it('lets a token through an Action that applies the limit itself', function (): void {
    $dispatcher = app(ActionDispatcher::class)->as(Actor::fromPrincipal(ApiToken::factory()->create()));

    expect($dispatcher->dispatch(ChecksMoneyLimitStubAction::class))->toBe('checked');
});

it('does not touch a person or the system', function (): void {
    $person = app(ActionDispatcher::class)->as(Actor::fromPrincipal(User::factory()->create()));
    $system = app(ActionDispatcher::class)->as(Actor::system('test'));

    expect($person->dispatch(MovesMoneyStubAction::class))->toBe('moved')
        ->and($system->dispatch(MovesMoneyStubAction::class))->toBe('moved');
});
