<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\BadgeMedium;
use Konventix\Admission\Enums\BadgeRoute;
use Konventix\Admission\Events\BadgeIssued;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeIssuance;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

/**
 * Writes one line of the badge ledger and announces `BadgeIssued` (D-ADM-05,
 * D-BDG-25): shared by the label stations' acknowledgements, the console's A6
 * print and batch, and the holder's download, so a reprint is derived from the
 * one ledger whichever way the badge was made. A reprint is an earlier entry
 * of the same medium: a label after an A6 is none, a second label is one.
 */
final class RecordBadgeIssuance
{
    public function handle(
        Admission $admission,
        BadgeMedium $medium = BadgeMedium::Label,
        BadgeRoute $route = BadgeRoute::Entrance,
        ?string $documentMediaId = null,
        ?string $issuedByUserId = null,
    ): BadgeIssuance {
        $issuance = DB::transaction(function () use ($admission, $medium, $route, $documentMediaId, $issuedByUserId): BadgeIssuance {
            // Reprint is a fact read from the ledger, not a caller's claim.
            $reprint = BadgeIssuance::withoutBrandScope()
                ->where('brand_id', $admission->brand_id)
                ->where('admission_id', $admission->id)
                ->where('medium', $medium->value)
                ->exists();

            $issuance = new BadgeIssuance([
                'admission_id' => $admission->id,
                'document_media_id' => $documentMediaId,
                'issued_by_user_id' => $issuedByUserId,
                'medium' => $medium->value,
                'route' => $route->value,
                'reprint' => $reprint,
                'issued_at' => now(),
            ]);
            // brand_id from the admission, not ambient context (ADR-0010).
            $issuance->forceFill(['brand_id' => $admission->brand_id])->save();

            return $issuance;
        });

        app(Metrics::class)->increment('admission_badges_issued_total', [
            'brand' => BrandSlugs::of($admission->brand_id),
            'medium' => $medium->value,
            'route' => $route->value,
            'reprint' => $issuance->reprint ? 'yes' : 'no',
        ]);

        event(new BadgeIssued(
            issuanceId: $issuance->id,
            admissionId: $admission->id,
            eventId: $admission->event_id,
            brandId: $admission->brand_id,
            medium: $medium->value,
            route: $route->value,
            documentMediaId: $documentMediaId,
            issuedByUserId: $issuedByUserId,
            reprint: $issuance->reprint,
            issuedAt: $issuance->issued_at->toIso8601String(),
        ));

        return $issuance;
    }
}
