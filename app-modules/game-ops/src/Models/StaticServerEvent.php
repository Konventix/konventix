<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One assignment of a catalogue server to an event (#760, D-GOP-19). The
 * event is a plain ULID, never a relation (ADR-0004). Written only by
 * `SaveStaticServer`.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $static_server_id
 * @property string $event_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class StaticServerEvent extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'game_ops_static_server_events';

    /** @var list<string> */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
