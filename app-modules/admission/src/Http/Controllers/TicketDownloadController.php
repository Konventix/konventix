<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Admission\Documents\TicketDocumentRenderer;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Queries\BoughtRegistrationAdmissionsQuery;
use Konventix\Admission\Queries\OwnHeldAdmissionQuery;
use Konventix\Admission\Support\TicketFileName;
use Konventix\Platform\Authorization\ActionDispatcher;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The buyer's whole file and the holder's single page (design §4.1, §7).
 * Authorised entirely on Admission's own columns, through own-row Queries
 * (ADR-0015 step 2) — never by reading a Registration row (ADR-0004), the
 * same reasoning that keeps Resources' seat picker off Registration's
 * tables. Stores nothing: `TicketDocumentRenderer::render()` returns
 * bytes, mirroring the badge (§4.4).
 */
final class TicketDownloadController
{
    /**
     * One page per admission the registration granted, in the order they
     * were issued, a revoked one never among them. `{registration}` stays
     * a plain ULID rather than a route-model binding — Admission may not
     * import Registration's model (ADR-0004) — so ownership is decided
     * entirely by `BoughtRegistrationAdmissionsQuery`: a stranger, a
     * registration id this module has never heard of and a registration
     * whose every admission was revoked all answer the same 404 (addendum
     * §5 #2) — a "download" opening to a blank document would be worse.
     */
    public function buyer(Request $request, string $registration, ActionDispatcher $dispatcher, TicketDocumentRenderer $renderer, TicketFileName $names): SymfonyResponse
    {
        $admissions = $dispatcher->query(BoughtRegistrationAdmissionsQuery::class, $registration)
            ->orderBy('created_at')
            ->get();

        abort_if($admissions->isEmpty(), 404);

        $bytes = $renderer->render($admissions);

        // Read by RecordTicketRenderMetrics (ADR-0059, design §9): this
        // response bundles one page per admission, not one page per
        // request.
        $request->attributes->set('konventix_ticket_pages', $admissions->count());

        return new Response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $names->for('tickets', $admissions->first()->event_id)),
        ]);
    }

    /**
     * The counterpart to `buyer()` above, and the only route that can ever
     * serve a staff admission's ticket: `registration_id` is null for one
     * (D-STF-01), so `buyer()` has nothing to key on for it. Only the
     * holder (`OwnHeldAdmissionQuery`); anybody else gets 404 (§5 #2).
     */
    public function holder(Request $request, string $admission, ActionDispatcher $dispatcher, TicketDocumentRenderer $renderer, TicketFileName $names): SymfonyResponse
    {
        $held = $dispatcher->query(OwnHeldAdmissionQuery::class)->whereKey($admission)->firstOrFail();

        abort_if($held->state === AdmissionState::Revoked, 404, __('This ticket has been revoked.'));

        $bytes = $renderer->render(collect([$held]));

        // Read by RecordTicketRenderMetrics (ADR-0059, design §9): exactly
        // one page, always, for this route.
        $request->attributes->set('konventix_ticket_pages', 1);

        return new Response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $names->for('ticket', $held->event_id)),
        ]);
    }
}
