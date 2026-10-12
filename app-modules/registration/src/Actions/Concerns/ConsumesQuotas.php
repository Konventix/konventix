<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions\Concerns;

use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Konventix\Registration\Events\QuotaExhausted;
use Konventix\Registration\Exceptions\QuotaExhaustedException;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;

/**
 * Shared by `SubmitRegistration` (one unit per submission) and
 * `AmendRegistration` (one unit per added admission — ADR-0036 amendments
 * consume capacity like any other materialization, so a sold-out quota
 * rejects the amendment instead of silently overbooking the venue).
 *
 * All-or-nothing under `lockForUpdate()`: every quota the type references is
 * checked before any is consumed, so a partial consume can never leave the
 * ledger short when a later quota turns out to be exhausted.
 *
 * The mirror image is `ReleasesQuotas`, which must give back the same number
 * of units — see its note on amendments.
 *
 * `SubmitRegistration` uses `consumeQuotasAtomically()` instead (#454): the
 * row lock of `consumeQuotas()` would be held for the whole submit tail
 * (order, confirmation, ~150 ms), and a 1000-buyer rush on one quota
 * measured 22.8 s lock waits on 2026-10-12. The atomic variant is called
 * last, so a row lock exists only from its UPDATE to the commit.
 *
 * `consumeQuota()` is the per-quota body `consumeQuotas()` loops over,
 * pulled out so `Listeners\AdjustQuotaOnPlaceSupplyChanged` (design §12b,
 * #282: a block or an operator reservation consumes a unit "as if it had
 * been sold") can reuse the same lock-then-mutate-then-emit path for the
 * single quota a category names, without the all-or-nothing capacity
 * pre-check above — a supply-side change is never refused for exhaustion,
 * it just makes the ledger honest.
 */
trait ConsumesQuotas
{
    private function consumeQuotas(RegistrationType $registrationType, int $units = 1): void
    {
        // In `quotas.id` order, declared on `RegistrationType::quotas()`
        // (#233): two concurrent submissions on two types sharing two
        // quotas used to lock them in opposite pivot-scan orders.
        /** @var Collection<int, Quota> $quotas */
        $quotas = $registrationType->quotas()->lockForUpdate()->get();

        foreach ($quotas as $quota) {
            if (! $quota->hasCapacityFor($units)) {
                throw QuotaExhaustedException::forQuota($quota);
            }
        }

        foreach ($quotas as $quota) {
            $this->consumeQuota($quota, $units, $registrationType->event_id);
        }
    }

    /**
     * Mutates an already-locked quota and emits `QuotaExhausted` the moment
     * it reaches zero remaining — same effect a sale has, called from
     * wherever the caller's own lock was taken.
     */
    private function consumeQuota(Quota $quota, int $units, string $eventId): void
    {
        $quota->consume($units);

        if ($quota->remaining() === 0) {
            event(new QuotaExhausted(
                quotaId: $quota->id,
                eventId: $eventId,
                brandId: $quota->brand_id,
                exhaustedAt: now()->toIso8601String(),
            ));
        }
    }

    /**
     * Consume `$units` from every quota of the type as late as possible,
     * each through one conditional UPDATE (`consumed + units <= capacity`)
     * in `quotas.id` order (#233) — the database is the arbiter, no prior
     * lock or read is needed (#454). Call it as the last step of the
     * owning transaction: the row lock the UPDATE takes is then held only
     * until the commit.
     *
     * A refused UPDATE throws; the surrounding transaction rolls back the
     * UPDATEs already done, so the ledger is never left short.
     */
    private function consumeQuotasAtomically(RegistrationType $registrationType, int $units): void
    {
        /** @var Collection<int, Quota> $quotas */
        $quotas = $registrationType->quotas()->get();

        foreach ($quotas as $quota) {
            // The brand condition stays explicit: the query leaves the
            // scope (a conversion on the admin host resolves no brand) but
            // never the row's own brand.
            $affected = Quota::withoutBrandScope()
                ->whereKey($quota->id)
                ->where('brand_id', $quota->brand_id)
                ->whereRaw('consumed + ? <= capacity', [$units])
                ->increment('consumed', $units, ['updated_at' => now()]);

            if ($affected === 0) {
                $this->throwQuotaRefusal($registrationType, $units, $quota);
            }
        }

        $this->emitQuotaExhaustedFor($quotas, $registrationType->event_id);
    }

    /**
     * Re-reads the quotas (fresh) after a refused UPDATE and throws what
     * `guardQuantity()` would have: "Only N left" when something is left
     * but not enough, otherwise the exhaustion.
     */
    private function throwQuotaRefusal(RegistrationType $registrationType, int $units, Quota $refused): never
    {
        $fresh = $registrationType->quotas()->get();

        $this->guardRemainingFor($fresh, $units);

        $blocking = $fresh->first(fn (Quota $quota): bool => $quota->remaining() === 0)
            ?? $fresh->firstWhere('id', $refused->id)
            ?? $refused;

        throw QuotaExhaustedException::forQuota($blocking);
    }

    /**
     * "Only :remaining left." when the scarcest quota has some units but
     * fewer than `$units`. A quota with none left is deliberately not
     * covered here: that is the waitlist case, not a form error.
     *
     * @param  Collection<int, Quota>  $quotas
     */
    private function guardRemainingFor(Collection $quotas, int $units): void
    {
        $remaining = $quotas->map(fn (Quota $quota): int => $quota->remaining())->min();

        if ($remaining !== null && $remaining > 0 && $remaining < $units) {
            throw ValidationException::withMessages([
                'quantity' => __('Only :remaining left.', ['remaining' => $remaining]),
            ]);
        }
    }

    /**
     * Emits `QuotaExhausted` for each quota the consume just emptied. The
     * post-update values are read back in one query (our own transaction
     * sees its UPDATEs; a concurrent consumer cannot have moved the rows
     * we hold locked on).
     *
     * @param  Collection<int, Quota>  $quotas
     */
    private function emitQuotaExhaustedFor(Collection $quotas, string $eventId): void
    {
        if ($quotas->isEmpty()) {
            return;
        }

        $current = Quota::withoutBrandScope()
            ->whereIn('id', $quotas->pluck('id'))
            ->get()
            ->keyBy('id');

        foreach ($quotas as $quota) {
            $after = $current->get($quota->id);

            if ($after !== null && $after->consumed >= $after->capacity) {
                event(new QuotaExhausted(
                    quotaId: $after->id,
                    eventId: $eventId,
                    brandId: $after->brand_id,
                    exhaustedAt: now()->toIso8601String(),
                ));
            }
        }
    }
}
