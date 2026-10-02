<?php

declare(strict_types=1);

namespace Konventix\Platform\Operators;

use Illuminate\Support\Collection;
use Konventix\Platform\Models\Brand;

/**
 * The operator's current pick of brand and event in the console shell,
 * held in the session on the admin host (ADR-0029 — the console has no
 * brand, so this is never a brand cookie). Lists that span brands or
 * events read it as the default of their own filter; it is a default the
 * user can clear per list, because "all brands" is a legitimate view of
 * an operator console.
 *
 * Holds no state of its own — every call reads the session — so a
 * long-lived Octane worker cannot leak one operator's pick into another
 * request.
 */
final class ConsoleSelection
{
    public const SESSION_BRAND = 'konventix.console.brand_id';

    public const SESSION_EVENT = 'konventix.console.event_id';

    public function brandId(): ?string
    {
        $value = session()->get(self::SESSION_BRAND);

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function eventId(): ?string
    {
        $value = session()->get(self::SESSION_EVENT);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The brands of a one-record-per-brand settings page with the selected
     * brand first (D-SEL-01): such a page shows every brand's record, so the
     * selection preselects rather than filters. With no selection, or a
     * selection that is not among them, the order stays as it is.
     *
     * @param  Collection<int, Brand>  $brands
     * @return Collection<int, Brand>
     */
    public function selectedFirst(Collection $brands): Collection
    {
        $selected = $this->brandId();

        return $selected === null
            ? $brands->values()
            : $brands->sortBy(fn (Brand $brand): int => (string) $brand->getKey() === $selected ? 0 : 1)->values();
    }

    public function select(?string $brandId, ?string $eventId): void
    {
        session()->put(self::SESSION_BRAND, $brandId);
        session()->put(self::SESSION_EVENT, $eventId);
    }
}
