<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions\Concerns;

use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The row half of ADR-0015 for Compliance's console and token-API writes
 * (step-5 R60): a brand row is written by whoever's console scope holds the
 * brand; an operator-wide row (`brand_id` null) — the text every brand
 * inherits, an operator-wide retention rule — only by an operator user or an
 * operator-level token. A named system actor (seeders, imports) passes.
 */
trait ChecksComplianceScope
{
    private function mayWriteRow(Actor $actor, ?string $brandId): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $scope = app(ConsoleScope::class);

        if (! $scope->isResolved()) {
            return false;
        }

        return $brandId === null ? $scope->allBrandsAllowed() : $scope->allows($brandId);
    }

    /** The first model argument is the row; its `brand_id` decides. */
    private function mayWriteRows(Actor $actor, mixed ...$arguments): bool
    {
        foreach ($arguments as $argument) {
            if ($argument instanceof Model) {
                $brandId = $argument->getAttributes()['brand_id'] ?? null;

                return $this->mayWriteRow($actor, $brandId === null ? null : (string) $brandId);
            }
        }

        return false;
    }
}
