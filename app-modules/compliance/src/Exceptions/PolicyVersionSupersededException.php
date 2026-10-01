<?php

declare(strict_types=1);

namespace Konventix\Compliance\Exceptions;

use RuntimeException;

/** A superseded version is history; publishing it again would undo a later publication. */
final class PolicyVersionSupersededException extends RuntimeException {}
