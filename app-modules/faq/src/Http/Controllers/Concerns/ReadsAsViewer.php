<?php

declare(strict_types=1);

namespace Konventix\Faq\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * The help page serves visitors as well as signed-in people
 * (public questions), and a Query needs an actor. A signed-in person reads as
 * themselves; a visitor reads as the named `faq:public` system actor, and
 * the Queries' builders narrow what that may return — the audience rule lives
 * in the Query, never in the actor (D-FAQ-04).
 */
trait ReadsAsViewer
{
    private function reader(Request $request, ActionDispatcher $dispatcher): ActionDispatcher
    {
        return $request->user() === null ? $dispatcher->as(Actor::system('faq:public')) : $dispatcher;
    }
}
