<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The row half of ADR-0015 for GameOps (D-GOP-15): after the dispatcher has
 * checked the capability, a person may act only on a brand inside their
 * **resolved** console scope that has `game-ops` switched on. A system actor
 * — a listener, a job, the scheduler, a verified webhook — always passes:
 * those paths gate on the module themselves and are greppable by name.
 *
 * The brand is the first argument that is a model carrying `brand_id`,
 * otherwise the first string argument that is a ULID (`SaveGame`'s and
 * `SaveConnection`'s leading `$brandId`). An Action that takes neither is
 * refused for people, which is the safe failure.
 */
trait AuthorizesBrandRows
{
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $brandId = $this->brandOfArguments($arguments);
        $scope = app(ConsoleScope::class);

        return $brandId !== null
            && $scope->isResolved()
            && $scope->allows($brandId)
            && app(ModuleGate::class)->isActiveForBrand(GameOpsServiceProvider::moduleName(), $brandId);
    }

    /**
     * @param  array<int|string, mixed>  $arguments
     */
    private function brandOfArguments(array $arguments): ?string
    {
        foreach ($arguments as $argument) {
            if ($argument instanceof Model) {
                $brandId = $argument->getAttributes()['brand_id'] ?? null;

                if ($brandId !== null) {
                    return (string) $brandId;
                }
            }
        }

        foreach ($arguments as $argument) {
            if (is_string($argument) && Str::isUlid($argument)) {
                return $argument;
            }
        }

        return null;
    }
}
