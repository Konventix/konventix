<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Konventix\Competition\Exceptions\BoardWriteRefusedException;
use Konventix\Competition\Exceptions\CompetitionLifecycleException;
use Konventix\Competition\Exceptions\StageDrawRefusedException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Providers\CompetitionServiceProvider;
use Konventix\Competition\Queries\CompetitionsAdminQuery;
use Konventix\Competition\Queries\DisciplinesAdminQuery;
use Konventix\Competition\Queries\PausesAdminQuery;
use Konventix\Competition\Queries\StagesAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * What the token API's Competition controllers share, and only lookups: the
 * brand of the path (`ResolveApiBrand`), the module gate, and a competition
 * or discipline of that brand through the same finder Queries as the console.
 *
 * A row of another brand answers 404, never 403, and a brand with Competition
 * off 403 (the write Actions refuse it alike). The capability checks are the
 * finder Queries' and the Actions', never this trait's (ADR-0073); the finders
 * narrow to the token's console scope themselves.
 */
trait ResolvesPlanningRows
{
    private function brand(Request $request): Brand
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        // /v1 is not gated by Pennant: reads honour the module gate like the writes (which their Actions refuse with a 403).
        abort_unless(app(ModuleGate::class)->isActiveForBrand(CompetitionServiceProvider::moduleName(), (string) $brand->getKey()), 403);

        return $brand;
    }

    private function competition(Request $request, ActionDispatcher $dispatcher, string $competition): Competition
    {
        $brandId = (string) $this->brand($request)->getKey();
        abort_unless(Str::isUlid($competition), 404);

        /** @var Competition */
        return $dispatcher->query(CompetitionsAdminQuery::class, [$brandId])->whereKey($competition)->firstOrFail();
    }

    private function discipline(Request $request, ActionDispatcher $dispatcher, string $discipline): Discipline
    {
        $brandId = (string) $this->brand($request)->getKey();
        abort_unless(Str::isUlid($discipline), 404);

        /** @var Discipline */
        return $dispatcher->query(DisciplinesAdminQuery::class, [$brandId])->whereKey($discipline)->firstOrFail();
    }

    private function stage(Request $request, ActionDispatcher $dispatcher, string $stage): Stage
    {
        $brandId = (string) $this->brand($request)->getKey();
        abort_unless(Str::isUlid($stage), 404);

        /** @var Stage */
        return $dispatcher->query(StagesAdminQuery::class, [$brandId])->whereKey($stage)->firstOrFail();
    }

    private function pause(Request $request, ActionDispatcher $dispatcher, string $pause): CompetitionPause
    {
        $brandId = (string) $this->brand($request)->getKey();
        abort_unless(Str::isUlid($pause), 404);

        /** @var CompetitionPause */
        return $dispatcher->query(PausesAdminQuery::class, [$brandId])->whereKey($pause)->firstOrFail();
    }

    /**
     * The module's own named refusals of a board or stage write, as the 409
     * the console shows on its `desk` field (`AnswersTheDesk`): a stage that
     * cannot go, a competition that is over, a pause the programme owns, an
     * event that is over. Anything else is a real failure and stays one.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function refusing(callable $work): mixed
    {
        try {
            return $work();
        } catch (StageDrawRefusedException|CompetitionLifecycleException|BoardWriteRefusedException $e) {
            throw new ConflictHttpException($e->getMessage(), $e);
        }
    }
}
