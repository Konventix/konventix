<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

use Illuminate\Database\Eloquent\Model;
use Konventix\Competition\Providers\CompetitionServiceProvider;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The row half of ADR-0015 for Competition's console writes: after the
 * dispatcher has checked the capability, a person may act only on a brand
 * inside their resolved console scope that has Competition switched on —
 * what `ScopesToOperator::ensureOperatorOwns()` demands of every console
 * request. A system actor always passes. A copy of Sponsoring's concern,
 * not an import (ADR-0004).
 */
trait ChecksConsoleBrand
{
    private function mayActOnBrand(Actor $actor, string $brandId): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $scope = app(ConsoleScope::class);

        return $brandId !== ''
            && $scope->isResolved()
            && $scope->allows($brandId)
            && app(ModuleGate::class)->isActiveForBrand(CompetitionServiceProvider::moduleName(), $brandId);
    }

    /**
     * Every model argument must belong to such a brand; an Action handed no
     * model is refused for people. `brand_id` is read raw: strict models
     * throw on a missing attribute.
     *
     * @param  array<int|string, mixed>  $arguments
     */
    private function mayActOnRows(Actor $actor, array $arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $brandIds = [];

        foreach ($arguments as $argument) {
            if ($argument instanceof Model) {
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
}
