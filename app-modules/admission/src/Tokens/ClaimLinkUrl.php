<?php

declare(strict_types=1);

namespace Konventix\Admission\Tokens;

use Illuminate\Support\Facades\URL;
use Konventix\Admission\Models\AdmissionClaimLink;

/**
 * The signed URL a claim link's recipient follows (ADR-0032), and how long
 * a link lives. Built here rather than in a controller so the expiry can
 * only ever come from the row: the signature's expiry is the link's own
 * `expires_at`, so the URL and the record cannot disagree about when the
 * offer closed — the way Registration's waitlist offer does it.
 *
 * Moved out of `IssueAdmissionClaimLink` in ADR-0015 step 2 (addendum §3.1,
 * R2): building a URL is not an operation anybody performs, and the ticket
 * manager and the invitation mail both rebuild it on every render.
 */
final class ClaimLinkUrl
{
    public const int LIFETIME_HOURS = 168;

    public function urlFor(AdmissionClaimLink $link): string
    {
        return URL::temporarySignedRoute(
            'admission.claim',
            $link->expires_at,
            ['link' => $link->id],
        );
    }
}
