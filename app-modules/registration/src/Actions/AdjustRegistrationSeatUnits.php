<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Seating\SeatUnitAdjustment;
use Konventix\Registration\Actions\Concerns\ConsumesQuotas;
use Konventix\Registration\Actions\Concerns\ReleasesQuotas;
use Konventix\Registration\Exceptions\SeatUnitGrowthRefusedException;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Stats\EventRegistrationStats;

/**
 * Registration's half of `Platform\Seating\SeatUnitLedger` (#611, ADR-0090,
 * row tickets design §5.3): moves the quota units a registration holds to a
 * new seat count — a row switched or moved to a row of another size, a row
 * re-taken at confirmation with another size — and consumes or releases the
 * difference on every quota of its type.
 *
 * Inside the caller's transaction (a nested `DB::transaction` is a
 * savepoint), in the lock order of the design's §6.3: the registration row
 * first, the quotas last, in `quotas.id` order (#233).
 *
 * - **Growth** is one conditional UPDATE per quota (`consumed + delta <=
 *   capacity`, `ConsumesQuotas`' arbiter, #454) inside a savepoint of its
 *   own: a quota that cannot take it rolls back the UPDATEs already made and
 *   the answer is `ok: false` with nothing written — the caller refuses its
 *   own change ("the quota has no seats left for a larger row").
 * - **Shrinking** releases the difference one unit at a time with a
 *   `QuotaReleased` each, as `ReduceRegistrationQuantity` does and for its
 *   reason: `PromoteFromWaitlist` makes one offer per release, and the seats
 *   a row gives back are worth one offer each to the single tickets sharing
 *   the quota (D-REG-28).
 * - **Idempotent per `changeId`**: the receipt (`registration_seat_unit_receipts`,
 *   keyed on the change) is written with the change; a second call with the
 *   same id answers the first one's units, `replayed: true`. It is read
 *   under the registration's lock, so two calls racing on one change
 *   serialise there and the second sees the first one's receipt.
 * - Only a registration that holds units can move: one cancelled or
 *   rejected has given them back (`not_holding`).
 *
 * Every quota read escapes `BrandScope` on the related model too: an
 * organiser's row move runs on the admin host, where the scope hardens to
 * zero rows and a relation query would pass vacuously (#236,
 * `.ai/rules/app-modules-src.md`).
 *
 * System-only (ADR-0015 step 2 R7): dispatched as `registration:seat-units`
 * by `Seating\RegistrationSeatUnitLedger`, the contract's binding.
 */
final class AdjustRegistrationSeatUnits implements AuthorizesRows, AuthorizingAction
{
    use ConsumesQuotas;
    use ReleasesQuotas;
    use SystemOnly;

    public function handle(string $brandId, string $registrationId, int $seatUnits, string $changeId): SeatUnitAdjustment
    {
        if ($seatUnits < 1) {
            return SeatUnitAdjustment::refused(SeatUnitAdjustment::REFUSED_INVALID_UNITS);
        }

        return DB::transaction(function () use ($brandId, $registrationId, $seatUnits, $changeId): SeatUnitAdjustment {
            /** @var Registration|null $registration */
            $registration = Registration::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->whereKey($registrationId)
                ->lockForUpdate()
                ->first();

            if ($registration === null) {
                return SeatUnitAdjustment::refused(SeatUnitAdjustment::REFUSED_UNKNOWN_REGISTRATION);
            }

            $receipt = DB::table('registration_seat_unit_receipts')->where('id', $changeId)->first();

            if ($receipt !== null) {
                return SeatUnitAdjustment::applied((int) $receipt->units_before, (int) $receipt->units_after, replayed: true);
            }

            if (! in_array($registration->status, EventRegistrationStats::ACTIVE_STATUSES, true)) {
                return SeatUnitAdjustment::refused(SeatUnitAdjustment::REFUSED_NOT_HOLDING);
            }

            $before = $registration->quotaUnits();
            $delta = $seatUnits - $before;
            $registrationType = $this->registrationTypeOf($registration);

            if ($delta > 0) {
                try {
                    DB::transaction(fn () => $this->consumeGrowth($registrationType, $delta));
                } catch (SeatUnitGrowthRefusedException) {
                    return SeatUnitAdjustment::refused(SeatUnitAdjustment::REFUSED_QUOTA_EXHAUSTED);
                }
            } elseif ($delta < 0) {
                $this->releaseShrink($registrationType, -$delta);
            }

            $registration->forceFill(['quota_units' => $seatUnits])->save();

            DB::table('registration_seat_unit_receipts')->insert([
                'id' => $changeId,
                'registration_id' => $registration->id,
                'units_before' => $before,
                'units_after' => $seatUnits,
                'created_at' => now(),
            ]);

            return SeatUnitAdjustment::applied($before, $seatUnits);
        });
    }

    /**
     * `$units` more on every quota of the type, each through one conditional
     * UPDATE in `quotas.id` order; the first refusal throws, and the caller's
     * savepoint undoes the UPDATEs already made.
     */
    private function consumeGrowth(RegistrationType $registrationType, int $units): void
    {
        $quotas = $this->quotasOf($registrationType);

        foreach ($quotas as $quota) {
            $affected = Quota::withoutBrandScope()
                ->whereKey($quota->id)
                ->where('brand_id', $quota->brand_id)
                ->whereRaw('consumed + ? <= capacity', [$units])
                ->increment('consumed', $units, ['updated_at' => now()]);

            if ($affected === 0) {
                throw new SeatUnitGrowthRefusedException;
            }
        }

        $this->emitQuotaExhaustedFor($quotas, $registrationType->event_id);
    }

    /**
     * `$units` back on every quota of the type, under the row lock, one unit
     * per `QuotaReleased` — re-read between releases, because
     * `PromoteOnQuotaReleased` runs synchronously and consumes the unit it
     * was offered on its own copy of the row (`ReduceRegistrationQuantity`).
     */
    private function releaseShrink(RegistrationType $registrationType, int $units): void
    {
        $quotas = $registrationType->quotas()
            ->withoutGlobalScope(BrandScope::class)
            ->lockForUpdate()
            ->get();

        foreach ($quotas as $quota) {
            for ($unit = 0; $unit < $units; $unit++) {
                $quota->refresh();

                $this->releaseQuota($quota, 1);
            }
        }
    }

    /**
     * @return Collection<int, Quota>
     */
    private function quotasOf(RegistrationType $registrationType): Collection
    {
        return $registrationType->quotas()
            ->withoutGlobalScope(BrandScope::class)
            ->get();
    }
}
