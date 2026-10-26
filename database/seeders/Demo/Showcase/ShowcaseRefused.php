<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use RuntimeException;

/**
 * The showcase seed will not run here, for the reason in the message: the
 * production environment, a scheduler alive on the instance, no or an
 * ambiguous operator, a `demo` brand that answers on another host, or (for
 * `--reset`) showcase rows shared with something outside the showcase.
 * Thrown before anything is written or deleted.
 */
final class ShowcaseRefused extends RuntimeException {}
