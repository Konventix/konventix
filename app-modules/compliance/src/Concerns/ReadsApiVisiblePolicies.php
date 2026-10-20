<?php

declare(strict_types=1);

namespace Konventix\Compliance\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Models\Policy;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The policies a token may address: its brands' own texts, and the
 * operator-wide ones only for an operator-level token. Shared by the three
 * token-API finders (step-5 Task 6 ruling 2).
 */
trait ReadsApiVisiblePolicies
{
    /** @return Builder<Policy> */
    private function visiblePolicies(): Builder
    {
        return Policy::withoutBrandScope()->where(function ($query): void {
            $query->whereIn('brand_id', app(ConsoleScope::class)->brandIds());

            if (app(ConsoleScope::class)->allBrandsAllowed()) {
                $query->orWhereNull('brand_id');
            }
        });
    }
}
