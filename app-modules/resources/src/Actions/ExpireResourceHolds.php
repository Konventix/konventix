<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Events\RowHoldRecorded;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;

/**
 * The hold sweep (design doc §9.7, SPEC.md "Hold expiry"): every `held`
 * booking whose `hold_expires_at` has passed becomes `expired` through
 * `ReleaseResourceBooking`, which frees its slot and emits
 * `ResourceBookingReleased` with reason `expired`.
 *
 * Three kinds of hold exist (ADR-0060, ADR-0090): clocked direct holds,
 * which this sweep ends; registration seat bookings, which are confirmed in
 * the same transaction as their hold and therefore never appear here; and a
 * row ticket's row, held on a clock at checkout until the payment confirms
 * it. A row claim's places expire **together**, one transaction per claim
 * (the claim locked first, then its held places, released all at once), and
 * the claim goes back to `unplaced` — keeping its row, which a later
 * confirmation takes again if it is still empty (design §6.4, §6.5). A row
 * never loses some of its places to the sweep and keeps the others. A hold
 * with no clock (`hold_expires_at` null) is never selected — a row held for
 * an approval, an invoice or a deferred payment never is.
 *
 * Runs with no brand in context (scheduler), so every release happens with
 * the booking's own brand set through `BrandContext::withBrand()` — the
 * listeners downstream read the ambient brand — and the context is
 * restored afterwards.
 *
 * The last run is written to the cache under `LAST_RUN_CACHE_KEY` on every
 * run, including empty ones. The S6 gauge
 * `resource_hold_sweep_last_run_timestamp_seconds` reads it through
 * `lastRunAt()`; the cache is Redis on the cluster, so the web role that
 * answers `/metrics` sees what the scheduler role wrote. A process-static
 * would not survive that boundary. It lives on the persistent store
 * (`cache.persistent_store`, noeviction) like the webhook heartbeats: on
 * the evictable cache instance an LRU pass would drop it, the gauge would
 * go absent, and `KonventixResourceHoldSweepStale` could never fire.
 *
 * ADR-0015 step 3 (R7): an inner, system-only Action. No person dispatches it on
 * its own; the listeners, commands and other system code dispatch it as their
 * named system actor.
 */
final class ExpireResourceHolds implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public const string LAST_RUN_CACHE_KEY = 'resources:expire-holds:last-run-at';

    public const string REASON_EXPIRED = 'expired';

    private const int CHUNK = 200;

    public function __construct(
        private readonly ReleaseResourceBooking $release,
    ) {}

    /**
     * @return int the number of holds expired
     */
    public function handle(): int
    {
        $expired = $this->expireRowClaims();

        ResourceBooking::withoutBrandScope()
            ->where('state', BookingState::Held)
            ->whereNotNull('hold_expires_at')
            ->where('hold_expires_at', '<', now())
            ->where(fn (Builder $query) => $query
                ->whereNull('claim_id')
                ->orWhereNotIn('claim_id', ResourceClaim::withoutBrandScope()->rowClaims()->select('id')))
            ->chunkById(self::CHUNK, function (Collection $bookings) use (&$expired): void {
                /** @var ResourceBooking $booking */
                foreach ($bookings as $booking) {
                    // Plain lookup, no `withoutGlobalScopes()` (item 7 of
                    // the 2026-09-10 fix wave, #278): `Brand` carries no
                    // global scope to strip, so the escape hatch documents
                    // a boundary that does not exist — the same finding
                    // `ModuleGate::isActiveForBrand()` fixed (#271).
                    $brand = Brand::query()->findOrFail($booking->brand_id);

                    app(BrandContext::class)->withBrand(
                        $brand,
                        fn (): ResourceBooking => $this->release->handle($booking, BookingState::Expired, self::REASON_EXPIRED),
                    );

                    $expired++;
                }
            });

        Cache::store((string) config('cache.persistent_store'))->forever(self::LAST_RUN_CACHE_KEY, now()->toIso8601String());

        return $expired;
    }

    /**
     * Every row claim with a lapsed hold, one transaction per claim (design
     * §6.5).
     */
    private function expireRowClaims(): int
    {
        $claimIds = ResourceBooking::withoutBrandScope()
            ->where('state', BookingState::Held)
            ->whereNotNull('hold_expires_at')
            ->where('hold_expires_at', '<', now())
            ->whereIn('claim_id', ResourceClaim::withoutBrandScope()->rowClaims()->select('id'))
            ->distinct()
            ->orderBy('claim_id')
            ->pluck('claim_id');

        $expired = 0;

        foreach ($claimIds as $claimId) {
            $expired += DB::transaction(fn (): int => $this->expireRowClaim((string) $claimId), attempts: 3);
        }

        return $expired;
    }

    /**
     * The claim first, then its held places — the lock order of every claim
     * writer — re-read under the lock: a confirmation may have confirmed or
     * taken the row again in the meantime.
     */
    private function expireRowClaim(string $claimId): int
    {
        $claim = ResourceClaim::withoutBrandScope()->whereKey($claimId)->lockForUpdate()->first();

        if ($claim === null) {
            return 0;
        }

        $held = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->where('state', BookingState::Held)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if (! $held->contains(fn (ResourceBooking $booking): bool => $booking->isExpired())) {
            return 0;
        }

        $brand = Brand::query()->findOrFail($claim->brand_id);

        return app(BrandContext::class)->withBrand($brand, function () use ($claim, $held): int {
            foreach ($held as $booking) {
                $this->release->handle($booking, BookingState::Expired, self::REASON_EXPIRED);
            }

            if ($claim->state !== ClaimState::Released) {
                $claim->forceFill(['state' => ClaimState::Unplaced])->save();
            }

            AfterCommit::dispatch(new RowHoldRecorded(
                brandId: $claim->brand_id,
                eventId: $claim->event_id,
                registrationId: $claim->registration_id,
                outcome: RowHoldRecorded::EXPIRED,
                claimId: $claim->id,
                seatRowId: $claim->seat_row_id,
            ));

            return $held->count();
        });
    }

    /**
     * When the sweep last completed, on any role — null before the first run.
     */
    public static function lastRunAt(): ?CarbonImmutable
    {
        $value = Cache::store((string) config('cache.persistent_store'))->get(self::LAST_RUN_CACHE_KEY);

        return is_string($value) ? CarbonImmutable::parse($value) : null;
    }
}
