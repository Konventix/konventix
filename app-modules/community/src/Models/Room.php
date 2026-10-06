<?php

declare(strict_types=1);

namespace Konventix\Community\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Konventix\Community\Database\Factories\RoomFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * The shoutbox's room (design §4.1, ADR-0067). First-class from the start,
 * even though 0.9.0 only ever creates an `Event` room: `subject_type` +
 * `subject_id` is a plain ULID pointer at another module's entity
 * (ADR-0014), created lazily on first read. Since 0.21.0 it serves every
 * room kind; an event room's `event_id` was backfilled from its
 * `subject_id` by the migration, and `RoomResolver::find()` heals one an
 * old pod created without it.
 *
 * `locked_at` holds the room open-but-read-only; `closed_at` is set by
 * `EventConcluded` and starts the 30-day retention clock. Both are
 * independent — a closed room is not necessarily locked first, and the room
 * row itself is never deleted, only its messages, mutes and reports are.
 *
 * `event_id` is the event whose conclusion closes this room, for every kind
 * (spec A7.4). `closed_at` is that retention clock and nothing else;
 * `subject_closed_at` is display state — the match or competition itself
 * ended — set and cleared by Competition-event listeners (Task 2.2); write
 * refusal stays the subject type's `canWrite()`. Both columns are written
 * **only** through `forceFill(...)->save()` on the model, never a bulk
 * `update()`: slice 3's `Room` observer pushes `room.closed`/`room.reopened`
 * from changes to either, and nothing else dispatches those.
 *
 * @property string $id
 * @property string $brand_id
 * @property RoomSubjectKind $subject_type
 * @property string $subject_id
 * @property string|null $event_id
 * @property CarbonImmutable|null $locked_at
 * @property string|null $locked_by_user_id
 * @property string|null $locked_reason
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable|null $subject_closed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Room extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<RoomFactory> */
    use HasFactory, HasUlids;

    protected $table = 'community_rooms';

    /**
     * `event_id` is fillable: it is set once, when `RoomResolver` creates the
     * room from its subject's `describe()`, and is not moderation or
     * retention state. The lock triple, `closed_at` and `subject_closed_at` are deliberately **not** here. No
     * database CHECK ties `locked_at`, `locked_by_user_id` and
     * `locked_reason` together — `LockRoom` and `UnlockRoom` writing all
     * three in one `forceFill` is the only thing that does — and `closed_at`
     * starts the retention clock, which is not something a mass assignment
     * should be able to set in passing. All four are written through
     * `forceFill` (or, in tests, an unguarded factory).
     *
     * @var list<string>
     */
    protected $fillable = [
        'subject_type',
        'subject_id',
        'event_id',
    ];

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * @return HasMany<RoomMute, $this>
     */
    public function mutes(): HasMany
    {
        return $this->hasMany(RoomMute::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subject_type' => RoomSubjectKind::class,
            'locked_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'subject_closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): RoomFactory
    {
        return RoomFactory::new();
    }
}
