<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Spatie\LaravelData\Data;

/** What resetting the visitors' theme choices on a brand did (#741): how many choices went. */
final class PlatformThemeResetData extends Data
{
    public function __construct(public readonly int $removed) {}
}
