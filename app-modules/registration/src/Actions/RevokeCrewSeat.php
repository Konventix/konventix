<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Imports\ImportContext;
use Konventix\Registration\Events\RegistrationActionRecorded;

/**
 * Takes a crew member's seat back (#803): cancels the free registration that
 * carried it, through `CancelRegistration`, whose path releases the claim and
 * the place as for any cancellation. Runs inside `ImportContext` so no
 * cancellation mail goes out (D-CRW-05).
 *
 * Idempotent: a person without a live crew seat registration is left alone,
 * and a replay finds nothing to cancel. Shares `GrantCrewSeat`'s person lock,
 * so a grant and a revoke of one person never interleave.
 *
 * System-only: dispatched as `registration:crew-seat-revoke` by the listener.
 */
final class RevokeCrewSeat implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public const string REASON_REVOKED = 'crew_seat_revoked';

    public function __construct(
        private readonly GrantCrewSeat $seats,
        private readonly CancelRegistration $cancel,
    ) {}

    public function handle(string $brandId, string $eventId, string $userId): int
    {
        return app(ImportContext::class)->run(fn (): int => DB::transaction(function () use ($brandId, $eventId, $userId): int {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['crew-seat:'.$brandId.':'.$eventId.':'.$userId]);

            $cancelled = 0;

            foreach ($this->seats->activeSeats($brandId, $eventId, $userId) as $registration) {
                $this->cancel->handle($registration, null, self::REASON_REVOKED);
                $cancelled++;

                AfterCommit::dispatch(new RegistrationActionRecorded('registration.crew-seat-revoked', $registration->id, $brandId, [
                    'event_id' => $eventId,
                    'user_id' => $userId,
                ]));
            }

            return $cancelled;
        }));
    }
}
