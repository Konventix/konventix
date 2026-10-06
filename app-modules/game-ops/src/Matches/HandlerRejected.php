<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

use RuntimeException;

/**
 * The handler refused the request, or no handler is installed. Not retryable.
 */
class HandlerRejected extends RuntimeException {}
