<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Queries\OwnAdmissionQuery;
use Konventix\Admission\Support\BuildTicketPage;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * One ticket, on screen (#292 §4.5). Reached by the holder and by the
 * manager (`buyer_user_id`) through `OwnAdmissionQuery`; anybody else gets
 * the 404 the PDF routes give (ADR-0015 R4, addendum §5 #2), and a revoked
 * ticket its own 404. The page itself is built by `Support\BuildTicketPage`
 * — `current()`, never `rotate()` (`.ai/rules/tickets.md`).
 */
final class TicketPageController
{
    public function show(Request $request, string $admission, ActionDispatcher $dispatcher, BuildTicketPage $page): Response
    {
        $own = $dispatcher->query(OwnAdmissionQuery::class)->whereKey($admission)->firstOrFail();

        abort_if($own->state === AdmissionState::Revoked, 404, __('This ticket has been revoked.'));

        return Inertia::render('admission/tickets/Show', $page->build($own, (string) $request->user()->getAuthIdentifier()));
    }
}
