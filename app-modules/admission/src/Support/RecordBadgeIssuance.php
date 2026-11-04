<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Events\BadgeIssued;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeIssuance;

/**
 * Writes one line of the badge ledger and announces `BadgeIssued` (D-ADM-05):
 * shared by the console's PDF badge (`IssueBadge`) and the label stations'
 * acknowledgements (#655), so a reprint is derived from the one ledger
 * whichever way the badge was made.
 */
final class RecordBadgeIssuance
{
    public function handle(Admission $admission, ?string $badgeTemplateId = null, ?string $issuedByUserId = null): BadgeIssuance
    {
        $issuance = DB::transaction(function () use ($admission, $badgeTemplateId, $issuedByUserId): BadgeIssuance {
            // Reprint is a fact read from the ledger, not a caller's claim.
            $reprint = BadgeIssuance::withoutBrandScope()
                ->where('brand_id', $admission->brand_id)
                ->where('admission_id', $admission->id)
                ->exists();

            $issuance = new BadgeIssuance([
                'admission_id' => $admission->id,
                'badge_template_id' => $badgeTemplateId,
                'issued_by_user_id' => $issuedByUserId,
                'reprint' => $reprint,
                'issued_at' => now(),
            ]);
            // brand_id from the admission, not ambient context (ADR-0010).
            $issuance->forceFill(['brand_id' => $admission->brand_id])->save();

            return $issuance;
        });

        event(new BadgeIssued(
            issuanceId: $issuance->id,
            admissionId: $admission->id,
            eventId: $admission->event_id,
            brandId: $admission->brand_id,
            badgeTemplateId: $badgeTemplateId,
            issuedByUserId: $issuedByUserId,
            reprint: $issuance->reprint,
            issuedAt: $issuance->issued_at->toIso8601String(),
        ));

        return $issuance;
    }
}
