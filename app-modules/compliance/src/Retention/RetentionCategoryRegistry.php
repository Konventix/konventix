<?php

declare(strict_types=1);

namespace Konventix\Compliance\Retention;

use Konventix\Compliance\Enums\RetentionClockStart;

/**
 * The retention categories some module actually discharges (ADR-0029, #698).
 *
 * A rule names a category and Compliance knows nothing about the tables
 * behind it — the owning module listens for `RetentionPeriodElapsed` and
 * deletes its own rows. That left a hole: a rule for a category no module
 * listens to saves, shows as active and deletes nothing, which reads as
 * compliance and is not. Each module therefore registers its categories here
 * from the provider hook that registers the listener, next to it, and the
 * console only accepts these (existing rows stay readable and editable).
 *
 * The clock is part of the registration because a listener acts on one kind
 * of signal only: an event-scoped listener ignores a signal without an event
 * id, so the same category on the other clock would also do nothing.
 *
 * Bound as a singleton in ComplianceServiceProvider; boot-time registrations
 * only, so a long-lived Octane worker may share it (as `GdprHandlerRegistry`).
 */
class RetentionCategoryRegistry
{
    /** @var array<string, RetentionClockStart> category => the clock its listener acts on */
    private array $categories = [];

    /** @var array<string, class-string<CountsRetention>> category => the class that counts what its listener would delete (#699) */
    private array $counters = [];

    /** @var array<string, int> category => the period the retention table proposes, in months (#699) */
    private array $proposedMonths = [];

    /**
     * @param  class-string<CountsRetention>|null  $counter  answers the dry-run report; a category without one is listed there as "no counter"
     * @param  int|null  $proposedMonths  the period `docs/data-retention.md` proposes; used by the report when no rule exists yet
     */
    public function register(string $category, RetentionClockStart $clockStart, ?string $counter = null, ?int $proposedMonths = null): void
    {
        $this->categories[$category] = $clockStart;

        if ($counter !== null) {
            $this->counters[$category] = $counter;
        }

        if ($proposedMonths !== null) {
            $this->proposedMonths[$category] = $proposedMonths;
        }
    }

    /**
     * @return class-string<CountsRetention>|null
     */
    public function counterOf(string $category): ?string
    {
        return $this->counters[$category] ?? null;
    }

    public function proposedMonthsOf(string $category): ?int
    {
        return $this->proposedMonths[$category] ?? null;
    }

    public function has(string $category): bool
    {
        return array_key_exists($category, $this->categories);
    }

    public function clockStartOf(string $category): ?RetentionClockStart
    {
        return $this->categories[$category] ?? null;
    }

    /**
     * @return array<string, RetentionClockStart>
     */
    public function all(): array
    {
        $categories = $this->categories;
        ksort($categories);

        return $categories;
    }
}
