<?php

declare(strict_types=1);

namespace Konventix\Messaging\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One person in one slot of an operator's weekly on-call pattern (#649 AP6,
 * D-NTF-10): on ISO weekday `weekday`, from `starts_at_time` to
 * `ends_at_time` in the roster's zone (`HH:MM:SS`). An end at or before the
 * start runs into the next day. Several people in a slot are several rows.
 *
 * @property string $id
 * @property string $operator_id
 * @property int $weekday
 * @property string $starts_at_time
 * @property string $ends_at_time
 * @property string $user_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class OnCallSlot extends Model
{
    use HasUlids;

    protected $table = 'messaging_on_call_slots';

    protected $fillable = ['operator_id', 'weekday', 'starts_at_time', 'ends_at_time', 'user_id'];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return ['weekday' => 'integer'];
    }
}
