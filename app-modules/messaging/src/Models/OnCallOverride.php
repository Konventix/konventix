<?php

declare(strict_types=1);

namespace Konventix\Messaging\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * An exception to the weekly on-call pattern (#649 AP6, D-NTF-10): from
 * `starts_at` to `ends_at` (UTC instants) `user_id` is on call instead of the
 * pattern. A null `user_id` means nobody, an explicit gap (D-NTF-11).
 *
 * @property string $id
 * @property string $operator_id
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property string|null $user_id
 * @property string|null $note
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class OnCallOverride extends Model
{
    use HasUlids;

    protected $table = 'messaging_on_call_overrides';

    protected $fillable = ['operator_id', 'starts_at', 'ends_at', 'user_id', 'note'];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime'];
    }
}
