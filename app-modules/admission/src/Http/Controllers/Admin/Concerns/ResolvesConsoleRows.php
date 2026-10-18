<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin\Concerns;

use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EventSummary;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The console's row finders (ADR-0015 "Reads", addendum §3.3), replacing
 * `ScopesToOperator`. The page's Query carries the page's capability, so an
 * account without it reads 403 whatever it asks for; the Query is handed the
 * console scope's brands and narrows to them itself, so a row outside the
 * scope — another operator's, a sibling brand's for a brand user — or an event
 * Admission has no summary of answers **404, never 403**: the console does not
 * confirm that somebody else's row exists.
 *
 * The scope is asked afresh on every call and never kept on `$this`: a
 * controller instance can outlive its request under Octane.
 */
trait ResolvesConsoleRows
{
    /**
     * @param  class-string<Query<EventSummary>>  $query
     */
    private function resolveEvent(ActionDispatcher $dispatcher, string $query, string $event): EventSummary
    {
        $summary = $dispatcher->query($query, app(ConsoleScope::class)->brandIds())
            ->where('event_id', $event)
            ->first();

        abort_if($summary === null, 404);

        return $summary;
    }

    /**
     * @param  class-string<Query<Admission>>  $query
     */
    private function resolveAdmission(ActionDispatcher $dispatcher, string $query, string $admission): Admission
    {
        return $dispatcher->query($query, app(ConsoleScope::class)->brandIds())->findOrFail($admission);
    }
}
