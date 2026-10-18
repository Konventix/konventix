<?php

declare(strict_types=1);

namespace Konventix\Platform\Tests\Fixtures\Dashboard;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Brand;

/**
 * A Query a dashboard card or attention provider of the tests reads
 * through: whoever holds `platform.view-diagnostics` may run it.
 *
 * @implements Query<Brand>
 */
final class DiagnosticsFixtureQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewDiagnostics;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Brand::query();
    }
}
