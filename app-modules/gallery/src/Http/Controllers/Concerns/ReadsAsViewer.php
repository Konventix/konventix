<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Gallery's participant surfaces serve visitors as well as signed-in people
 * (public galleries), and a Query needs an actor. A signed-in person reads as
 * themselves; a visitor reads as the named `gallery:public` system actor, and
 * the Queries' builders narrow what that may return — the audience rule lives
 * in the Query, never in the actor (spec D2).
 */
trait ReadsAsViewer
{
    private function reader(Request $request, ActionDispatcher $dispatcher): ActionDispatcher
    {
        return $request->user() === null ? $dispatcher->as(Actor::system('gallery:public')) : $dispatcher;
    }
}
