<?php

declare(strict_types=1);

namespace Konventix\Admission\Enums;

/**
 * Why a ticket lock is no longer held (ADR-0085), carried by
 * `Events\AdmissionUnlocked` as its backing string — the contract origin
 * modules match on.
 *
 * - `Released` — the origin itself gave the lock up (`AdmissionLockReleased`);
 *   nothing for it to react to.
 * - `Revoked` — the admission stopped being valid (cancellation, quantity
 *   reduction, refund, a crew release): the person's record no longer rests
 *   on a ticket. The revocation's own reason code travels beside it.
 * - `Refused` — the lock was asked for an admission that could not be
 *   locked (unknown, revoked, another holder, another event or brand), so no
 *   lock was ever written. The origin reacts as to `Revoked`.
 */
enum AdmissionUnlockReason: string
{
    case Released = 'released';
    case Revoked = 'revoked';
    case Refused = 'refused';
}
