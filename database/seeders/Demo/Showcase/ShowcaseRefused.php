<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use RuntimeException;

/**
 * The showcase seed will not run here, for the reason in the message: the
 * production environment, no or an ambiguous operator, a `demo` brand that
 * answers on another host. Thrown before anything is written.
 */
final class ShowcaseRefused extends RuntimeException {}
