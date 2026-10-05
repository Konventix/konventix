<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions\Concerns;

use Illuminate\Database\Eloquent\Model;
use Konventix\Gallery\Providers\GalleryServiceProvider;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The row half of ADR-0015 for Gallery (spec Part D): after the dispatcher has
 * checked the capability, a person may act only on a brand inside their
 * **resolved** console scope that has Gallery switched on — what
 * `ScopesToOperator::ensureOperatorOwns()` demanded of every console request.
 * A system actor — a job, the moderation removal — always passes: those paths
 * are greppable by name.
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
            && app(ModuleGate::class)->isActiveForBrand(GalleryServiceProvider::moduleName(), $brandId);
    }

    /**
     * Every model argument must belong to such a brand (a move names two
     * galleries: both); an Action handed no model is refused for people, which
     * is the safe failure. `brand_id` is read raw: strict models throw on a
     * missing attribute.
     */
    private function mayActOnRows(Actor $actor, mixed ...$arguments): bool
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
