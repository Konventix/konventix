<?php

declare(strict_types=1);

namespace Konventix\Admission\Doors;

use Konventix\Admission\Enums\CheckInRejectionReason;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Tokens\VerifyAdmissionToken;

/**
 * Turns a scanned KVX1 code into the admission it names, for the console's
 * Check-in tab (#328, spec §4.1, D-ENT-08). Reads only: the check-in that
 * follows goes through `CheckInFromConsole`, which locks the admission, scopes
 * it to the event again and applies every door rule.
 *
 * The order is `RecordScan`'s token half — signature, expiry, event, known
 * admission, supersession — so the console gives the reason the door would.
 * A refusal is returned, not thrown: it is an ordinary answer for the tab to
 * show. Signature verification uses the brand's own keys, so a code of
 * another brand fails as `invalid_signature`; a code of another event of this
 * brand is `wrong_event` (D-ENT-08: event-scoped).
 */
final class ResolveScannedAdmission
{
    public function __construct(private readonly VerifyAdmissionToken $verifyToken) {}

    public function resolve(string $token, string $brandId, string $eventId): Admission|CheckInRejectionReason
    {
        $verification = $this->verifyToken->handle($token, $brandId);
        $payload = $verification['payload'];

        if ($payload === null) {
            return CheckInRejectionReason::InvalidSignature;
        }

        if ($verification['expired']) {
            return CheckInRejectionReason::TokenExpired;
        }

        if ($payload->eventId !== $eventId) {
            return CheckInRejectionReason::WrongEvent;
        }

        $admission = Admission::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereKey($payload->admissionId)
            ->first();

        if ($admission === null) {
            return CheckInRejectionReason::UnknownAdmission;
        }

        if ($admission->event_id !== $eventId) {
            return CheckInRejectionReason::WrongEvent;
        }

        if ($this->verifyToken->isSuperseded($payload, $admission)) {
            return CheckInRejectionReason::NonceSuperseded;
        }

        return $admission;
    }
}
