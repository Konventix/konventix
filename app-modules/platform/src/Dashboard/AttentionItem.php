<?php

declare(strict_types=1);

namespace Konventix\Platform\Dashboard;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * One line of the "needs attention" list (#503): what (`label`, already
 * translated by the provider), how many, since when the oldest has waited
 * (null when the age says nothing), where to act, and whether it is merely
 * waiting (`info`) or overdue (`warning`). An item with a count below one is
 * dropped by the registry.
 */
final readonly class AttentionItem
{
    public const string SEVERITY_INFO = 'info';

    public const string SEVERITY_WARNING = 'warning';

    public function __construct(
        public string $key,
        public string $label,
        public int $count,
        public ?CarbonImmutable $oldestAt,
        public string $url,
        public string $severity = self::SEVERITY_INFO,
    ) {
        if (! in_array($severity, [self::SEVERITY_INFO, self::SEVERITY_WARNING], true)) {
            throw new InvalidArgumentException("Unknown attention severity {$severity}.");
        }
    }
}
