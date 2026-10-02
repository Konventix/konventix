<?php

declare(strict_types=1);

namespace Konventix\Platform\Operators;

use Attribute;

/**
 * Names the console-selection class of an admin controller (D-SEL-02,
 * 0.17.0 spec §6). Read by the classification test and by the selection
 * bar, which greys out on operator-level pages.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class ConsoleSelectionClass
{
    public function __construct(public readonly SelectionClass $class) {}
}
