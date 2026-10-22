<?php

declare(strict_types=1);

namespace Konventix\Resources\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * The receipt of a row-seat reminder (#614, D-RES-13): one row per row claim,
 * person and stage, written under the claim's lock before the mail is queued
 * and handed back when the send threw (`Actions\RemindRowSeats`). It names a
 * person, so it is exported and deleted with them (`ResourcesGdprHandler`).
 * No factory: a test sends the reminders rather than inventing receipts.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $claim_id
 * @property string $user_id
 * @property string $stage
 * @property Carbon $sent_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ResourceRowReminder extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $fillable = ['claim_id', 'user_id', 'stage', 'sent_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
        ];
    }
}
