<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions\Concerns;

use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The console row half of ADR-0015 for Messaging (addendum §3): after the
 * dispatcher has checked the capability, a person may act only on a brand
 * inside their **resolved** console scope. Messaging is a kernel module, so
 * there is no module gate. A system actor always passes: jobs, listeners,
 * commands and webhooks are greppable by their `messaging:` name.
 *
 * Commerce's variant, plus a `Brand` argument as its own brand subject
 * (`SendTestMail`, `SaveTemplateOverride`, `ResetTemplateOverride` take the
 * brand itself, which carries no `brand_id`).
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
}
