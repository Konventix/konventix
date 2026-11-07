<?php

declare(strict_types=1);

namespace Konventix\Platform\Permissions;

use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Users\UserDirectory;

/**
 * The type-ahead behind assigning a role (#377), shared by the console and the
 * token API (#741): accounts whose name, email or username contains the term,
 * and only those in the searcher's reach: every account for an operator user,
 * the active brand's members for a brand user. The caller has already proved
 * the capability (a `RolesQuery` dispatch).
 */
final class RoleCandidateSearch
{
    public const MIN_CHARACTERS = 2;

    public const LIMIT = 10;

    public function __construct(
        private readonly ConsoleScope $scope,
        private readonly UserDirectory $directory,
    ) {}

    /** @return list<array{id: string, name: string, email: string, username: string}> */
    public function search(string $term): array
    {
        $term = trim($term);

        if (mb_strlen($term) < self::MIN_CHARACTERS) {
            return [];
        }

        return $this->directory->search(
            mb_substr($term, 0, 100),
            $this->scope->allBrandsAllowed() ? null : $this->scope->brandIds(),
            self::LIMIT,
        );
    }
}
