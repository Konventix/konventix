<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers\Rcon;

use RuntimeException;

/**
 * An RCON call that did not happen: unreachable, refused, wrong password or
 * a malformed answer. The message never carries the command or the password.
 */
final class RconFailed extends RuntimeException {}
