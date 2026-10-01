<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization\Exceptions;

use LogicException;

/** A dispatch with no authenticated principal and no explicit `as()` — a programming error, never a silent pass. */
final class MissingActor extends LogicException {}
