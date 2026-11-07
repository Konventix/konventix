<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Data;

/** The body of `POST servers/{server}:toggle` (#751): on or off, as the console's switch. */
final class StaticServerToggleData extends Data
{
    public function __construct(
        #[Required, BooleanType]
        public readonly bool $enabled,
    ) {}
}
