<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Queries\HeldAdmissionsQuery;
use Konventix\Admission\Queries\ManagedAdmissionsQuery;
use Konventix\Admission\Support\BuildMyTickets;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The holder's own tickets (design §4.1, §7): every admission the
 * signed-in account holds, whichever registration — or none, for a staff
 * admission (D-STF-01) — produced it, and below them the tickets this
 * person bought for others (#292 §4.5). Both lists are own-row Queries
 * (ADR-0015 step 2); events are named from this module's own summary and
 * holders are handles (ADR-0065), in `Support\BuildMyTickets`.
 */
final class MyTicketsController
{
    public function index(ActionDispatcher $dispatcher, BuildMyTickets $build): Response
    {
        $held = $dispatcher->query(HeldAdmissionsQuery::class)->orderByDesc('created_at')->get();

        // The tickets this person bought but does not hold (#292 §4.5):
        // a manager who holds none of their group's tickets still needs a
        // way in, and this is it.
        $managed = $dispatcher->query(ManagedAdmissionsQuery::class)->orderByDesc('created_at')->get();

        return Inertia::render('admission/tickets/Index', $build->build($held, $managed));
    }
}
