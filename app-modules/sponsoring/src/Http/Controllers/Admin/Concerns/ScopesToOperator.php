<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Http\Controllers\Admin\Concerns;

use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Providers\SponsoringServiceProvider;

/**
 * Keeps Sponsoring's console to the brands this console user may see
 * (ADR-0029, #163) that run Sponsoring. A copy of Staffing's concern, not an
 * import: a module never uses another module's non-event class (ADR-0004).
 *
 * Every console query here escapes `BrandScope`, which hardens to zero rows
 * on the admin host — so nothing else stops a console account of operator Y
 * that knows a sponsor ULID of operator X. A row outside the scope answers
 * **404, never 403**; the capability check stays first in every method.
 *
 * It is also the console's module gate (ADR-0003): the admin host resolves
 * no brand, so `ensure-module:sponsoring` cannot be route middleware; a brand
 * with `sponsoring` off counts as a stranger's.
 */
trait ScopesToOperator
{
    /**
     * The event as Sponsoring knows it, if its brand is in the console scope
     * and runs Sponsoring; 404 otherwise, and 404 for an event this module
     * has no summary of (never announced, not yet backfilled).
     */
    private function findEventSummary(string $event): EventSummary
    {
        /** @var EventSummary|null $summary */
        $summary = EventSummary::withoutBrandScope()->where('event_id', $event)->first();

        abort_if($summary === null, 404);

        $this->ensureOperatorOwns($summary->brand_id);

        return $summary;
    }

    private function findSponsor(string $sponsor): Sponsor
    {
        /** @var Sponsor|null $model */
        $model = Sponsor::withoutBrandScope()->find($sponsor);

        abort_if($model === null, 404);

        $this->ensureOperatorOwns($model->brand_id);

        return $model;
    }

    private function ensureOperatorOwns(string $brandId): void
    {
        if (in_array($brandId, $this->operatorBrandIds(), true)) {
            return;
        }

        // A brand this console user may see, with the module off: say so
        // (#420). Any other brand stays a plain 404 — no existence leak.
        throw_if(app(ConsoleScope::class)->allows($brandId), new ModuleInactiveInConsole(SponsoringServiceProvider::moduleName()));

        abort(404);
    }

    /**
     * The brands this console user may see that have `sponsoring` on, asked
     * per brand through `isActiveForBrand()`, which never touches the
     * ambient brand. Asked afresh on every call and never kept on `$this`: a
     * controller can outlive its request under Octane.
     *
     * @return list<string>
     */
    private function operatorBrandIds(): array
    {
        $gate = app(ModuleGate::class);

        return array_values(array_filter(
            app(ConsoleScope::class)->brandIds(),
            static fn (string $brandId): bool => $gate->isActiveForBrand(SponsoringServiceProvider::moduleName(), $brandId),
        ));
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function operatorBrandOptions(): array
    {
        $ids = $this->operatorBrandIds();

        return array_values(array_filter(
            app(ConsoleScope::class)->brandOptions(),
            static fn (array $option): bool => in_array($option['id'], $ids, true),
        ));
    }
}
