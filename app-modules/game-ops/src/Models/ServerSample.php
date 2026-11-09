<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One minute of one server's status (#760, D-GOP-24). Written by the poll
 * only, never updated through the model, pruned after
 * `game-ops.status.history_retention_days`. Carries a `brand_id` but, like
 * `WebhookReceipt`, no brand scope: the poll has no brand, and every read
 * goes through `ServerHistoryQuery`, which narrows to the given brands.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $target_type
 * @property string $target_id
 * @property CarbonImmutable $minute
 * @property bool $online
 * @property int|null $players
 * @property int|null $max_players
 * @property int|null $latency_ms
 */
class ServerSample extends Model
{
    use HasUlids;

    public $timestamps = false;

    protected $table = 'game_ops_server_samples';

    /** @var list<string> */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'minute' => 'immutable_datetime',
            'online' => 'boolean',
            'players' => 'integer',
            'max_players' => 'integer',
            'latency_ms' => 'integer',
        ];
    }
}
