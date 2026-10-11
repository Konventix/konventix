<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions\Concerns;

use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The console row half of ADR-0015 for Commerce (spec §2): after the
 * dispatcher has checked the capability, a person may act only on a brand
 * inside their **resolved** console scope — what the controllers' finders
 * demanded of every console request. Commerce is a core module, so there is
 * no module gate (Content's variant). A system actor always passes: jobs,
 * listeners, commands and webhooks are greppable by their `commerce:` name.
 */
trait ChecksConsoleBrand
{
    private function mayActOnBrand(Actor $actor, string $brandId): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $scope = app(ConsoleScope::class);

        return $brandId !== '' && $scope->isResolved() && $scope->allows($brandId);
    }

    /**
     * Every model argument must belong to such a brand; an Action handed no
     * model is refused for people, which is the safe failure. `brand_id` is
     * read raw: strict models throw on a missing attribute.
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

    /**
     * A list of brand ULIDs (the bulk Actions' argument): non-empty, and every
     * one inside the resolved console scope.
     */
    private function mayActOnBrands(Actor $actor, mixed $brandIds): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        if (! is_array($brandIds) || $brandIds === []) {
            return false;
        }

        foreach ($brandIds as $brandId) {
            if (! is_string($brandId) || ! $this->mayActOnBrand($actor, $brandId)) {
                return false;
            }
        }

        return true;
    }
}
