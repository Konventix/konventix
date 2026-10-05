<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use RuntimeException;

/**
 * The provider refused the request itself (a 4xx problem other than
 * configuration). A bug on our side; not retryable.
 */
class ProviderRejected extends RuntimeException {}
