<?php

declare(strict_types=1);

use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Concerns\NarrowsToConsoleScope;
use Konventix\Admission\Models\Admission;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The two console concerns the converted Admission console reads and writes
 * through (Tasks 8–9): the row rule of its Actions and the scope narrowing
 * of its Queries. Exercised through a probe that exposes the private
 * methods; the Actions and Queries that use them pin the rest.
 */
function admissionConsoleConcernsProbe(): object
{
    return new class
    {
        use ChecksConsoleBrand;
        use NarrowsToConsoleScope;

        public function brand(Actor $actor, string $brandId): bool
        {
            return $this->mayActOnBrand($actor, $brandId);
        }

        public function rows(Actor $actor, mixed ...$arguments): bool
        {
            return $this->mayActOnRows($actor, ...$arguments);
        }

        /**
         * @param  list<string>  $brandIds
         * @return list<string>
         */
        public function scope(Actor $actor, array $brandIds): array
        {
            return $this->withinScope($actor, $brandIds);
        }
    };
}

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->operator = Operator::query()->findOrFail($this->brand->operator_id);
    $this->sibling = Brand::factory()->for($this->operator)->create();
    $this->row = (new Admission)->forceFill(['brand_id' => $this->brand->id]);
    $this->siblingRow = (new Admission)->forceFill(['brand_id' => $this->sibling->id]);
});

it('lets a system actor act on and read every brand', function (): void {
    $system = Actor::system('admission:test');
    $probe = admissionConsoleConcernsProbe();

    expect($probe->brand($system, $this->sibling->id))->toBeTrue()
        ->and($probe->rows($system))->toBeTrue()
        ->and($probe->scope($system, [$this->brand->id, $this->sibling->id]))->toBe([$this->brand->id, $this->sibling->id]);
});

it('keeps a brand user to the brand they work in', function (): void {
    $desk = brandConsoleUser($this->brand, ['platform.access-admin']);
    $scope = app(ConsoleScope::class);
    $scope->resolve($this->operator, $desk);
    $scope->activate($this->brand->id);
    $actor = Actor::fromPrincipal($desk);
    $probe = admissionConsoleConcernsProbe();

    expect($probe->brand($actor, $this->brand->id))->toBeTrue()
        ->and($probe->brand($actor, $this->sibling->id))->toBeFalse()
        ->and($probe->brand($actor, ''))->toBeFalse()
        ->and($probe->rows($actor, $this->row))->toBeTrue()
        ->and($probe->rows($actor, $this->row, $this->siblingRow))->toBeFalse()
        ->and($probe->rows($actor, 'no model at all'))->toBeFalse()
        ->and($probe->scope($actor, [$this->brand->id, $this->sibling->id]))->toBe([$this->brand->id]);
});

it('lets an operator user act on every brand of the operator', function (): void {
    [, $admin] = attendeeConsoleOperator($this->brand, ['platform.access-admin'], $this->operator, 'admin.admission-concerns.test');
    app(ConsoleScope::class)->resolve($this->operator, $admin);
    $actor = Actor::fromPrincipal($admin);
    $probe = admissionConsoleConcernsProbe();

    expect($probe->brand($actor, $this->sibling->id))->toBeTrue()
        ->and($probe->rows($actor, $this->row, $this->siblingRow))->toBeTrue()
        ->and($probe->scope($actor, [$this->brand->id, $this->sibling->id]))->toBe([$this->brand->id, $this->sibling->id]);
});

it('refuses to act for a person whose console scope was never resolved, and lets such a read ask for what it names', function (): void {
    $actor = Actor::fromPrincipal(User::factory()->create());
    $probe = admissionConsoleConcernsProbe();

    expect($probe->brand($actor, $this->brand->id))->toBeFalse()
        ->and($probe->rows($actor, $this->row))->toBeFalse()
        ->and($probe->scope($actor, [$this->brand->id]))->toBe([$this->brand->id]);
});
