<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Http\Controllers\Admin\Concerns;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Sponsoring\Models\CompetitionSummary;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Providers\SponsoringServiceProvider;
use Konventix\Sponsoring\Queries\CompetitionSummariesQuery;
use Konventix\Sponsoring\Queries\EventSummariesQuery;
use Konventix\Sponsoring\Queries\SponsorsQuery;

/**
 * Keeps Sponsoring's console to the brands this console user may see
 * (ADR-0029, #163) that run Sponsoring. A copy of Staffing's concern, not an
 * import: a module never uses another module's non-event class (ADR-0004).
 *
 * Since the ADR-0015 conversion every row is found through a Query narrowed
 * to the console scope — the capability is checked first, by the Query, so a
 * person without it is told 403 before any 404 — and the row's brand is then
 * held to the module gate here. A row outside the scope answers **404, never
 * 403**.
 *
 * It is also the console's module gate (ADR-0003): the admin host resolves no
 * brand, so `ensure-module:sponsoring` cannot be route middleware; a brand
 * with `sponsoring` off counts as a stranger's.
 */
trait ScopesToOperator
{
    /**
     * The page's capability, asked before the request body or the module is
     * looked at: a person without it gets 403 where the gate used to answer,
     * never a 422 or a 404. The empty brand list reads nothing; the call *is*
     * the check.
     */
    private function requireManageSponsors(ActionDispatcher $dispatcher): void
    {
        $dispatcher->query(SponsorsQuery::class, []);
    }

    /**
     * The event as Sponsoring knows it, if its brand is in the console scope
     * and runs Sponsoring; 404 otherwise, and 404 for an event this module
     * has no summary of (never announced, not yet backfilled).
     */
    private function findEventSummary(ActionDispatcher $dispatcher, string $event): EventSummary
    {
        /** @var EventSummary|null $summary */
        $summary = $dispatcher->query(EventSummariesQuery::class, app(ConsoleScope::class)->brandIds())
            ->where('event_id', $event)
            ->first();

        abort_if($summary === null, 404);

        $this->ensureOperatorOwns($summary->brand_id);

        return $summary;
    }

    /**
     * The competition as Sponsoring knows it, if its brand is in the console
     * scope and runs Sponsoring; 404 otherwise, and 404 for a competition
     * this module has no summary of (not yet backfilled by
     * `competition:announce-competitions`).
     */
    private function findCompetitionSummary(ActionDispatcher $dispatcher, string $competition): CompetitionSummary
    {
        /** @var CompetitionSummary|null $summary */
        $summary = $dispatcher->query(CompetitionSummariesQuery::class, app(ConsoleScope::class)->brandIds())
            ->where('competition_id', $competition)
            ->first();

        abort_if($summary === null, 404);

        $this->ensureOperatorOwns($summary->brand_id);

        return $summary;
    }

    private function findSponsor(ActionDispatcher $dispatcher, string $sponsor): Sponsor
    {
        /** @var Sponsor|null $model */
        $model = $dispatcher->query(SponsorsQuery::class, app(ConsoleScope::class)->brandIds())->find($sponsor);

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
