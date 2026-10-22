<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners;

use Konventix\Resources\Events\RowClaimMoved;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Support\RowSeatMails;

/**
 * Tells every holder who lost their pick in a row move (ADR-0090 point 6,
 * design §7.3 step 6, D-RES-12: "holders without a counterpart become
 * unpicked and are told"): one `resources.row-seat-unpicked` mail each
 * (#614's template and `RowSeatMails::sendUnpicked()`), after the move has
 * committed. A ticket without a holder has nobody to tell — the buyer sees it
 * on "Meine Registrierung".
 *
 * Reads only Resources' own read models (`resource_admissions`, the claim,
 * the event window, the rows). Not gated: the move already happened, and a
 * holder whose seat it removed must hear about it whatever the module switch
 * says now. Scoped bindings are resolved inside handle()
 * (.ai/rules/listeners.md).
 */
final class NotifyHoldersOnRowClaimMoved
{
    public function handle(RowClaimMoved $event): void
    {
        if ($event->outcome !== RowClaimMoved::MOVED || $event->unpickedAdmissionIds === [] || $event->toSeatRowId === null) {
            return;
        }

        $claim = ResourceClaim::withoutBrandScope()->where('brand_id', $event->brandId)->find($event->claimId);
        $window = ResourceEventWindow::forEvent($event->brandId, $event->eventId);
        $rows = SeatRow::withoutBrandScope()->withTrashed()
            ->where('brand_id', $event->brandId)
            ->whereIn('id', array_values(array_filter([$event->toSeatRowId, $event->fromSeatRowId])))
            ->pluck('label', 'id');
        $rowLabel = $rows->get($event->toSeatRowId);

        if ($claim === null || $window === null || ! is_string($rowLabel)) {
            return;
        }

        $previousRowLabel = $event->fromSeatRowId === null ? $rowLabel : (string) ($rows->get($event->fromSeatRowId) ?? $rowLabel);
        $mails = app(RowSeatMails::class);

        $holders = ResourceAdmission::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->whereIn('id', $event->unpickedAdmissionIds)
            ->whereNotNull('holder_user_id')
            ->where('state', '!=', ResourceAdmission::STATE_REVOKED)
            ->orderBy('id')
            ->get(['id', 'holder_user_id']);

        foreach ($holders as $admission) {
            $mails->sendUnpicked($claim, $window, $previousRowLabel, $rowLabel, (string) $admission->holder_user_id, $admission->id);
        }
    }
}
