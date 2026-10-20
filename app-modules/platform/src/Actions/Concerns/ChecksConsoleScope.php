<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Concerns;

use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The row half of ADR-0015 for Platform's console writes (step-5 R64): a
 * person (or a token, whose scope the API group resolves) acts on a brand of
 * their resolved console scope; operator-level settings and operator-wide
 * rows (a null brand) need an operator user. System actors pass.
 */
trait ChecksConsoleScope
{
    private function mayActOnBrand(Actor $actor, ?string $brandId): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $scope = app(ConsoleScope::class);

        return is_string($brandId) && $brandId !== '' && $scope->isResolved() && $scope->allows($brandId);
    }

    /** Every model argument's brand (a `Brand` is its own) must be in scope. */
    private function mayActOnRows(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $brandIds = [];

        foreach ($arguments as $argument) {
            if ($argument instanceof Brand) {
                $brandIds[] = (string) $argument->getKey();
            } elseif ($argument instanceof Model) {
                $brandIds[] = (string) ($argument->getAttributes()['brand_id'] ?? '');
            }
        }

        if ($brandIds === []) {
            return false;
        }

        foreach ($brandIds as $brandId) {
            if (! $this->mayActOnBrand($actor, $brandId)) {
                return false;
            }
        }

        return true;
    }

    private function mayActAsOperator(Actor $actor): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $scope = app(ConsoleScope::class);

        return $scope->isResolved() && $scope->allBrandsAllowed();
    }

    /** A brand row in scope; an operator-wide one (null) for operator users only. */
    private function mayWriteScopeRow(Actor $actor, ?string $brandId): bool
    {
        return $brandId === null ? $this->mayActAsOperator($actor) : $this->mayActOnBrand($actor, $brandId);
    }
}
