<?php

declare(strict_types=1);

namespace Konventix\Platform\Permissions;

use BackedEnum;

/**
 * A module's `Enums\Permission` implements this to name the cases that only
 * make sense for the operator (#163, D-CON-05): they are excluded from every
 * brand default role and refused on any brand-scoped role. Undeclared means
 * "grantable to brands".
 */
interface DeclaresOperatorOnlyCapabilities
{
    /**
     * @return list<BackedEnum>
     */
    public static function operatorOnly(): array;
}
