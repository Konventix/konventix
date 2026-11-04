<?php

declare(strict_types=1);

namespace Konventix\Community\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Konventix\Community\Enums\ConnectStatus;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A connection between two accounts of one brand (#655, D-BDG-04/05): the
 * requester asked, the addressee answers. One row per unordered pair and
 * brand (see the migration), so asking again after a decline or a withdrawal
 * reuses the row. `requester_id` / `addressee_id` are Identity's ULIDs without
 * a foreign key (ADR-0014); the people are read through `CommunityProfile`,
 * Community's own read model.
 *
 * `brand_id` is written with `forceFill()` by the actions, never mass-assigned
 * (`BelongsToBrand`, `.ai/rules/models.md`).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $requester_id
 * @property string $addressee_id
 * @property string|null $event_id
 * @property ConnectStatus $status
 * @property string|null $blocked_by_user_id
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable|null $responded_at
 * @property CarbonImmutable|null $declined_at
 */
class ProfileConnection extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'community_profile_connections';

    protected $fillable = ['requester_id', 'addressee_id', 'event_id', 'status', 'requested_at', 'responded_at'];

    /**
     * The other person of the pair, as seen by `$userId`.
     */
    public function otherUserId(string $userId): string
    {
        return $this->requester_id === $userId ? $this->addressee_id : $this->requester_id;
    }

    public function involves(string $userId): bool
    {
        return $this->requester_id === $userId || $this->addressee_id === $userId;
    }

    /**
     * Rows of the pair `$a`/`$b`, whoever asked.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeBetween(Builder $query, string $a, string $b): Builder
    {
        return $query->where(fn (Builder $inner) => $inner
            ->where(fn (Builder $pair) => $pair->where('requester_id', $a)->where('addressee_id', $b))
            ->orWhere(fn (Builder $pair) => $pair->where('requester_id', $b)->where('addressee_id', $a)));
    }

    /**
     * Rows that involve `$userId` on either side.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInvolving(Builder $query, string $userId): Builder
    {
        return $query->where(fn (Builder $inner) => $inner->where('requester_id', $userId)->orWhere('addressee_id', $userId));
    }

    /**
     * @return BelongsTo<CommunityProfile, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(CommunityProfile::class, 'requester_id');
    }

    /**
     * @return BelongsTo<CommunityProfile, $this>
     */
    public function addressee(): BelongsTo
    {
        return $this->belongsTo(CommunityProfile::class, 'addressee_id');
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'status' => ConnectStatus::class,
            'requested_at' => 'immutable_datetime',
            'responded_at' => 'immutable_datetime',
            'declined_at' => 'immutable_datetime',
        ];
    }
}
