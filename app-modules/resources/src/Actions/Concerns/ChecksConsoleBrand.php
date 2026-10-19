<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions\Concerns;

use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The row half of ADR-0015 for Resources' console Actions (addendum §2.2):
 * after the dispatcher has checked the capability, a **person** may act only
 * on a brand inside their resolved console scope. Staffing's rule without the
 * module-gate term (the plan, category and seat consoles work regardless of
 * the module switch). A system actor — a listener, a command, a seeder —
 * and an API-token actor pass: the token's brand is fixed by
 * `ResolveApiBrand` and every row a token reaches was found through an
 * ambient-brand Query (R19).
 */
trait ChecksConsoleBrand
{
    private function mayActOnBrand(Actor $actor, string $brandId): bool
    {
        if ($actor->type !== ActorType::User) {
            return true;
        }

        $scope = app(ConsoleScope::class);

        return $brandId !== ''
            && $scope->isResolved()
            && $scope->allows($brandId);
    }

    /**
     * Every model argument must belong to such a brand; an Action handed no
     * model is refused for people, which is the safe failure. `brand_id` is
     * read raw: strict models throw on a missing attribute.
     */
    private function mayActOnRows(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type !== ActorType::User) {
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
