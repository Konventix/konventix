<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * The public shop serves visitors as well as signed-in people, and a Query
 * needs an actor. A signed-in person reads as themselves; a visitor reads as
 * the named `commerce:public` system actor, and the Query's builder narrows
 * what that may return — the visibility rule lives in the Query, never in the
 * actor (spec D2). A copy of Gallery's concern: a module imports no other
 * module's non-event class (ADR-0004).
 */
trait ReadsAsViewer
{
    private function reader(Request $request, ActionDispatcher $dispatcher): ActionDispatcher
    {
        return $request->user() === null ? $dispatcher->as(Actor::system('commerce:public')) : $dispatcher;
    }
}
