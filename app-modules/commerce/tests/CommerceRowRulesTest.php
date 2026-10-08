<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Actions\Concerns\ChecksPayer;
use Konventix\Commerce\Enums\Permission;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The two row rules every Commerce Action uses (spec §2): console rows need a
 * resolved console scope that allows the brand; buyer rows need the payer.
 * A system actor passes both. Exercised through anonymous holders, because no
 * Action uses them yet.
 */
function commerceRowRules(): object
{
    return new class
    {
        use ChecksConsoleBrand;
        use ChecksPayer;

        public function brand(Actor $actor, string $brandId): bool
        {
            return $this->mayActOnBrand($actor, $brandId);
        }

        public function payer(Actor $actor, ?string $payerUserId): bool
        {
            return $this->mayActAsPayer($actor, $payerUserId);
        }
    };
}

it('lets a system actor through both rules', function (): void {
    $system = Actor::system('commerce:test');

    expect(commerceRowRules()->brand($system, 'any-brand'))->toBeTrue()
        ->and(commerceRowRules()->payer($system, null))->toBeTrue();
});

it('refuses a person on a brand outside an unresolved console scope', function (): void {
    $person = Actor::fromPrincipal(User::factory()->create());

    expect(commerceRowRules()->brand($person, (string) Str::ulid()))->toBeFalse()
        ->and(commerceRowRules()->brand($person, ''))->toBeFalse();
});

it('lets only the payer act as the payer', function (): void {
    $payer = User::factory()->create();
    $other = User::factory()->create();

    expect(commerceRowRules()->payer(Actor::fromPrincipal($payer), (string) $payer->getKey()))->toBeTrue()
        ->and(commerceRowRules()->payer(Actor::fromPrincipal($other), (string) $payer->getKey()))->toBeFalse()
        ->and(commerceRowRules()->payer(Actor::fromPrincipal($payer), null))->toBeFalse();
});

it('asserts authorization denial when an unsigned-in person lacks the capability', function (): void {
    commerceAssertDenied(CommerceRowRulesDenialTestAction::class);
});

/**
 * A test-only Action that returns false on authorize to exercise the denial
 * helper — no signed-in person holds the capability, so the refusal happens
 * from authorize() (ADR-0015 "Denials").
 */
final class CommerceRowRulesDenialTestAction implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): Permission
    {
        return Permission::ViewOrders;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return false;
    }
}
