<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin\Concerns;

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * For console controllers that take a route-bound `{brand}` (#163, design
 * §4): the route model binding resolves any brand at all, a sibling of the
 * user's brand or another operator's, so the scope is consulted here.
 */
trait EnsuresBrandVisible
{
    /** 404 unless the route-bound brand is one this console user may see (#163). Never 403: the console does not confirm a sibling exists. */
    private function ensureBrandVisible(Brand $brand): void
    {
        abort_unless(app(ConsoleScope::class)->allows((string) $brand->getKey()), 404);
    }
}
