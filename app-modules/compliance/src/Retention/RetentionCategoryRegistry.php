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

    public function register(string $category, RetentionClockStart $clockStart): void
    {
        $this->categories[$category] = $clockStart;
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
