<?php

declare(strict_types=1);

namespace Konventix\Platform\Permissions;

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\OperatorContext;

/**
 * Which team a role of the token API belongs to (#741): a brand named by its
 * slug, or the operator itself when none is named. The console picks a team
 * from a list of ids it was handed; an API client names a brand by slug, so
 * this is the slug-to-team step, held to the same reach as the console's
 * (`RoleConsoleReader::reachableTeamIds`). A team out of reach is no team:
 * the caller answers 404, never 403.
 */
final class RoleTeams
{
    public function __construct(
        private readonly ConsoleScope $scope,
        private readonly OperatorContext $operators,
        private readonly RoleConsoleReader $reader,
    ) {}

    /** The team id of `$brandSlug`, or the operator's when null; null when out of reach or unknown. */
    public function teamIdFor(?string $brandSlug): ?string
    {
        $reachable = $this->reader->reachableTeamIds($this->scope);

        if ($brandSlug === null || $brandSlug === '') {
            $operatorId = $this->operators->current()?->getKey();

            return $operatorId !== null && in_array((string) $operatorId, $reachable, true) ? (string) $operatorId : null;
        }

        $brandId = Brand::query()->where('operator_id', $this->operators->current()?->getKey())->where('slug', $brandSlug)->value('id');

        return is_string($brandId) && in_array($brandId, $reachable, true) ? $brandId : null;
    }
}
