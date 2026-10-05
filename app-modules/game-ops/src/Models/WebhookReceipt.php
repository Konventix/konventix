<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * "This event id from this source was processed" (spec §8.1). Operator-wide
 * and never updated; `PruneWebhookReceipts` removes rows after the
 * retention window.
 *
 * @property string $id
 * @property string $source
 * @property string $event_id
 * @property CarbonImmutable $received_at
 */
class WebhookReceipt extends Model
{
    use HasUlids;

    public $timestamps = false;

    protected $table = 'game_ops_webhook_receipts';

    /** @var list<string> */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'received_at' => 'immutable_datetime',
        ];
    }
}
