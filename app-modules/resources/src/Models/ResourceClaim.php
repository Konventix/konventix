<?php

declare(strict_types=1);

namespace Konventix\Resources\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use Konventix\Resources\Database\Factories\ResourceClaimFactory;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\RowAwaiting;
use Konventix\Resources\Enums\SeatingMode;

/**
 * A seating entitlement as Resources knows it (ADR-0060 point 8, D-EVT-06):
 * created by the confirmation listener from a `seating` grant, placed by
 * `AssignPlacesToRegistration`, released with the registration. The
 * categories it may be placed in are its own snapshot (D-EVT-07), so
 * eligibility never needs Registration.
 *
 * Registration and user ids are plain ULIDs (ADR-0014). `registrant_user_id`
 * is what authorises the picker and is nulled on erasure.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string $registration_id
 * @property string|null $registrant_user_id
 * @property string|null $amendment_id
 * @property list<string> $resource_type_ids
 * @property SeatingMode $seating_mode
 * @property int $quantity
 * @property ClaimState $state
 * @property string|null $seat_row_id
 * @property int|null $row_seats_min
 * @property int|null $row_seats_max
 * @property string|null $group_name
 * @property string|null $source where the claim came from: `crew_seat` for a crew member's seat (#803), null otherwise
 * @property CarbonImmutable|null $operator_changed_at
 * @property CarbonImmutable|null $confirmed_at
 * @property RowAwaiting|null $awaiting why the row waits for its registration (#614)
 * @property CarbonImmutable|null $awaiting_since
 * @property CarbonImmutable|null $settlement_due_on the bank transfer's day (#614)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ResourceClaim extends Model
{
    /** The grant `source` Registration marks a crew member's seat with (#803). */
    public const string SOURCE_CREW_SEAT = 'crew_seat';

    use BelongsToBrand;

    /** @use HasFactory<ResourceClaimFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'event_id',
        'registration_id',
        'registrant_user_id',
        'amendment_id',
        'resource_type_ids',
        'seating_mode',
        'quantity',
        'state',
        'seat_row_id',
        'row_seats_min',
        'row_seats_max',
        'group_name',
        'source',
    ];

    /**
     * @param  Builder<ResourceClaim>  $query
     * @return Builder<ResourceClaim>
     */
    public function scopeForRegistration(Builder $query, string $registrationId): Builder
    {
        return $query->where($query->qualifyColumn('registration_id'), $registrationId);
    }

    /**
     * @param  Builder<ResourceClaim>  $query
     * @return Builder<ResourceClaim>
     */
    public function scopeUnplaced(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('state'), ClaimState::Unplaced->value);
    }

    /**
     * Row claims only (ADR-0090): a claim made from a row grant carries its
     * size range from the start, before any row is held.
     *
     * @param  Builder<ResourceClaim>  $query
     * @return Builder<ResourceClaim>
     */
    public function scopeRowClaims(Builder $query): Builder
    {
        return $query->whereNotNull($query->qualifyColumn('row_seats_min'));
    }

    /** A claim of a row ticket (ADR-0090): it books a whole row or nothing. */
    public function isRowClaim(): bool
    {
        return $this->row_seats_min !== null && $this->row_seats_max !== null;
    }

    /**
     * @return HasMany<ResourceBooking, $this>
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(ResourceBooking::class, 'claim_id');
    }

    /**
     * The bookings that occupy a place right now — `held` or `confirmed`,
     * the same predicate the exclusion constraint uses.
     *
     * @return HasMany<ResourceBooking, $this>
     */
    public function activeBookings(): HasMany
    {
        return $this->bookings()->whereIn('state', BookingState::occupyingValues());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'resource_type_ids' => 'array',
            'seating_mode' => SeatingMode::class,
            'quantity' => 'integer',
            'state' => ClaimState::class,
            'row_seats_min' => 'integer',
            'row_seats_max' => 'integer',
            'operator_changed_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'awaiting' => RowAwaiting::class,
            'awaiting_since' => 'immutable_datetime',
            'settlement_due_on' => 'immutable_date',
        ];
    }

    protected static function newFactory(): ResourceClaimFactory
    {
        return ResourceClaimFactory::new();
    }
}
