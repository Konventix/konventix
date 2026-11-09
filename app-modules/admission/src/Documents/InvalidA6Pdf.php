<?php

declare(strict_types=1);

namespace Konventix\Admission\Documents;

use RuntimeException;

/**
 * The uploaded badge PDF is not usable; the message is the sentence the
 * operator reads.
 */
final class InvalidA6Pdf extends RuntimeException {}
