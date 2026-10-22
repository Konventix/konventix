<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Konventix\Admission\Data\ClaimLandingData;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\Person;

/**
 * What a claim link offers, before the button that takes it (#292 §4.5):
 * the event from this module's own summary, the inviter as a handle
 * (ADR-0065, D-IDP-15 — on this page and in the mail that carried the link
 * alike) and the link's expiry as an ISO 8601 instant, which the page shows
 * in the reader's zone and language (ADR-0088). The controller found
 * the link through `ClaimLinkQuery` and decided "already holder of
 * another" through `HeldAdmissionsQuery`; nothing here decides access.
 */
final class BuildClaimLanding
{
    public function build(AdmissionClaimLink $link, Admission $admission, bool $alreadyHolderOfAnother, string $claimUrl): ClaimLandingData
    {
        $event = EventSummary::query()->where('event_id', $admission->event_id)->first();

        return ClaimLandingData::from([
            'linkId' => $link->id,
            'eventName' => $event?->name,
            'eventSlug' => $event?->slug,
            'role' => $admission->role,
            'managerUsername' => $admission->buyer_user_id === null
                ? null
                : Person::query()->find($admission->buyer_user_id)?->username,
            'intendedEmail' => $link->intended_email,
            'expiresAt' => $link->expires_at->toIso8601String(),
            'alreadyHolderOfAnother' => $alreadyHolderOfAnother,
            'claimUrl' => $claimUrl,
        ]);
    }
}
