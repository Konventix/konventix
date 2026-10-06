<?php

declare(strict_types=1);

namespace Konventix\Community\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * What one person has read in one room (spec A7.1). Written only by
 * `MarkRoomRead`, which never moves it backwards.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $room_id
 * @property string $user_id
 * @property string $last_read_message_id
 * @property CarbonImmutable|null $updated_at
 */
class RoomRead extends Model
{
    use BelongsToBrand;
    use HasUlids;

    public const CREATED_AT = null;

    protected $table = 'community_room_reads';

    protected $fillable = ['room_id', 'user_id', 'last_read_message_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['updated_at' => 'immutable_datetime'];
    }
}
