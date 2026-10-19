<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin\Concerns;

use Illuminate\Http\Request;
use Konventix\Competition\Desk\DeskPowers;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Providers\CompetitionServiceProvider;
use Konventix\Competition\Queries\CompetitionsAdminQuery;
use Konventix\Competition\Queries\DisciplinesAdminQuery;
use Konventix\Competition\Queries\EntrantsAdminQuery;
use Konventix\Competition\Queries\MatchesAdminQuery;
use Konventix\Competition\Queries\PausesAdminQuery;
use Konventix\Competition\Queries\ScoreEntriesAdminQuery;
use Konventix\Competition\Queries\StagesAdminQuery;
use Konventix\Competition\Queries\TeamsAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Keeps a competition console to the admin host's own brands (ADR-0029).
 *
 * Every row is read through a finder Query (ADR-0015 step 4, R26) that
 * escapes `BrandScope` — the scope hardens to zero rows on the admin host —
 * and narrows to the console scope, so a row outside it is simply not
 * there. The finders are the view Queries; the write capability is the
 * Action's.
 *
 * A row of another operator answers **404, never 403**: the console does not
 * confirm that somebody else's competition exists. The order is the
 * addendum's (§8 #1, #2): the view finder Query runs first, so an account
 * without the finder Query's capability (usually `view-competitions`) reads 403 whatever it asks for; the write
 * capability is the Action's, decided at the dispatch; on a store the
 * validation runs before it. Same shape as Platform's
 * `BrandMenuAdminController`, Community's `ModerationController` and
 * Agenda's `AgendaAdminController`.
 *
 * **It is also the console's module gate** (design §9: every screen "honours
 * the module gate", ADR-0003). The admin host resolves no brand, so
 * `ensure-module:competition` cannot be route middleware here. The brand a row
 * belongs to is known, though, and a brand with `competition` switched off
 * counts as a stranger's: its rows answer 404, the lists leave it out, and the
 * brand pickers do not offer it. That is Agenda's reading
 * (`ModuleGate::isActiveForBrand()` in `AgendaAdminController`), applied in
 * the one place every console controller of this module already asks. A
 * row of a brand in scope with `competition` off renders the console's
 * "module not enabled" page (`ModuleInactiveInConsole`, still a 404, #420);
 * the navigation entries hide while the module is off for the selected
 * brand, or for every brand in scope (`ConsoleModuleActivation`).
 */
trait ScopesToOperator
{
    /**
     * 404 unless the brand is one this console user may see (#163) and runs
     * Competition.
     */
    private function ensureOperatorOwns(string $brandId): void
    {
        if (in_array($brandId, $this->operatorBrandIds(), true)) {
            return;
        }

        // A brand this console user may see, with the module off: say so
        // (#420). Any other brand stays a plain 404 — no existence leak.
        throw_if(app(ConsoleScope::class)->allows($brandId), new ModuleInactiveInConsole(CompetitionServiceProvider::moduleName()));

        abort(404);
    }

    /**
     * The brands this console user may see (`ConsoleScope`, #163: every brand
     * of the admin host's operator for an operator user, the brands they hold
     * a role on for a brand user) that have `competition` switched on.
     *
     * The gate is asked per brand through `isActiveForBrand()`, which never
     * touches the ambient brand context. An operator has a handful of brands,
     * so this costs a handful of Pennant lookups per console request.
     *
     * Asked afresh on every call and never kept on `$this`: a controller
     * instance can outlive its request under Octane, and a brand list held
     * on it would answer for the next request's user.
     *
     * @return list<string>
     */
    private function operatorBrandIds(): array
    {
        $gate = app(ModuleGate::class);

        return array_values(array_filter(
            app(ConsoleScope::class)->brandIds(),
            static fn (string $brandId): bool => $gate->isActiveForBrand(CompetitionServiceProvider::moduleName(), $brandId),
        ));
    }

    /**
     * The brand picker, narrowed to the brands this console user may see
     * that run Competition. A caller that already holds the id list passes it
     * in: each `operatorBrandIds()` is one module-gate sweep (#370).
     *
     * @param  list<string>|null  $brandIds
     * @return list<array{id: string, name: string}>
     */
    private function operatorBrandOptions(?array $brandIds = null): array
    {
        $ids = $brandIds ?? $this->operatorBrandIds();

        return array_values(array_filter(
            app(ConsoleScope::class)->brandOptions(),
            static fn (array $option): bool => in_array($option['id'], $ids, true),
        ));
    }

    /**
     * Every event the console knows, less those of another operator's
     * brands.
     *
     * @return list<array{id: string, name: string, brandId: string}>
     */
    private function operatorEvents(ConsoleEventSources $sources): array
    {
        $brandIds = $this->operatorBrandIds();

        return array_values(array_filter(
            $sources->eventsFor(null),
            fn (array $event): bool => in_array($event['brandId'], $brandIds, true),
        ));
    }

    /**
     * A competition of the console scope (`CompetitionsAdminQuery`), or 404;
     * a brand in scope with Competition off answers the console's "module
     * not enabled" page (`ensureOperatorOwns()`).
     */
    private function competitionRow(ActionDispatcher $dispatcher, string $competition): Competition
    {
        /** @var Competition $model */
        $model = $dispatcher->query(CompetitionsAdminQuery::class, app(ConsoleScope::class)->brandIds())->whereKey($competition)->firstOrFail();

        $this->ensureOperatorOwns($model->brand_id);

        return $model;
    }

    private function stageRow(ActionDispatcher $dispatcher, string $stage): Stage
    {
        /** @var Stage $model */
        $model = $dispatcher->query(StagesAdminQuery::class, app(ConsoleScope::class)->brandIds())->whereKey($stage)->firstOrFail();

        $this->ensureOperatorOwns($model->brand_id);

        return $model;
    }

    private function pauseRow(ActionDispatcher $dispatcher, string $pause): CompetitionPause
    {
        /** @var CompetitionPause $model */
        $model = $dispatcher->query(PausesAdminQuery::class, app(ConsoleScope::class)->brandIds())->whereKey($pause)->firstOrFail();

        $this->ensureOperatorOwns($model->brand_id);

        return $model;
    }

    private function disciplineRow(ActionDispatcher $dispatcher, string $discipline): Discipline
    {
        /** @var Discipline $model */
        $model = $dispatcher->query(DisciplinesAdminQuery::class, app(ConsoleScope::class)->brandIds())->whereKey($discipline)->firstOrFail();

        $this->ensureOperatorOwns($model->brand_id);

        return $model;
    }

    private function entrantRow(ActionDispatcher $dispatcher, string $entrant): Entrant
    {
        /** @var Entrant $model */
        $model = $dispatcher->query(EntrantsAdminQuery::class, app(ConsoleScope::class)->brandIds())->whereKey($entrant)->firstOrFail();

        $this->ensureOperatorOwns($model->brand_id);

        return $model;
    }

    private function teamRow(ActionDispatcher $dispatcher, string $team): CompetitionTeam
    {
        /** @var CompetitionTeam $model */
        $model = $dispatcher->query(TeamsAdminQuery::class, app(ConsoleScope::class)->brandIds())->whereKey($team)->firstOrFail();

        $this->ensureOperatorOwns($model->brand_id);

        return $model;
    }

    private function matchRow(ActionDispatcher $dispatcher, string $match): CompetitionMatch
    {
        /** @var CompetitionMatch $model */
        $model = $dispatcher->query(MatchesAdminQuery::class, app(ConsoleScope::class)->brandIds())->whereKey($match)->firstOrFail();

        $this->ensureOperatorOwns($model->brand_id);

        return $model;
    }

    private function scoreEntryRow(ActionDispatcher $dispatcher, string $entry): ScoreEntry
    {
        /** @var ScoreEntry $model */
        $model = $dispatcher->query(ScoreEntriesAdminQuery::class, app(ConsoleScope::class)->brandIds())->whereKey($entry)->firstOrFail();

        $this->ensureOperatorOwns($model->brand_id);

        return $model;
    }

    /** The signed-in console user's desk powers (R25). */
    private function deskPowers(Request $request): DeskPowers
    {
        return DeskPowers::of(Actor::fromPrincipal($request->user() ?? abort(401)));
    }
}
