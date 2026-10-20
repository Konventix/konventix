<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use RuntimeException;

/** A mail the parser cannot take apart (#562 §10.2): moved to `Unrecognised`, outcome `malformed`. */
final class MalformedMail extends RuntimeException {}
