<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions\Concerns;

use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The row half of ADR-0015 for Admission's console Actions (step 2,
 * addendum §3.2): after the dispatcher has checked the capability, a person
 * may act only on a brand inside their **resolved** console scope — what
 * `Http\Controllers\Admin\Concerns\ScopesToOperator` demands of every
 * console request. Staffing's concern of the same name without its module
 * gate: Admission is Core and never gated (ADR-0063). A system actor — a
 * listener, a command, the door device (R6) — always passes; those paths
 * are greppable by name.
 */
// @phpstan-ignore trait.unused (no console Action uses it yet; delete this line in the commit that adds the first `use ChecksConsoleBrand;`)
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
