<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

use RuntimeException;

/**
 * The handler could not be asked (timeout, connection error, 5xx). Retryable.
 */
class HandlerUnavailable extends RuntimeException {}
