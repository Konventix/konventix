<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Actions\Concerns\ChecksPayer;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;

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
