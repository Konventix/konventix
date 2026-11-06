<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * `PATCH /settings/shortcuts`: the switch for the console's plain-key
 * shortcuts (D-SRC-13, #677). Its own request rather than a field of the
 * profile form, because a checkbox that is absent when unchecked would turn
 * the shortcuts off whenever the profile is saved from a page without the
 * switch (a brand host).
 */
#[TypeScript]
final class ConsoleShortcutsData extends Data
{
    public function __construct(
        public readonly bool $enabled,
    ) {}
}
