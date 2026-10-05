<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use RuntimeException;

/**
 * The brand's connection is wrong (credentials, scope, unknown template, no
 * driver). Not retryable: the desk or the operator has to fix configuration.
 */
class ProviderMisconfigured extends RuntimeException {}
