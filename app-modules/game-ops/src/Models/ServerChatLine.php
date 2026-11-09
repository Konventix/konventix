<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One line of a catalogue server's chat in the console (D-GOP-21, D-GOP-27,
 * #760), Minecraft or CS2: `in` was said by a player (the plugin's webhook,
 * the CS2 log, or TMT2 for a match), `out` is a desk answer. `source` says
 * where `in` came from: `server` or `match` (a match played on the server);
 * `is_team` marks CS2 team chat, which never leaves the console. The table's
 * name is historical.
 * `text` is encrypted at rest and `$hidden` from serialisation, so a stray
 * `toArray()` never carries what somebody said. There is no user id by
 * design: the in-game name is all the plugin sends and nothing links it to
 * an account. Written only by `RecordServerChatLines` and
 * `ReplyInServerChat`, pruned by `PruneMinecraftChatLines`.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $static_server_id
 * @property string $direction
 * @property string $source
 * @property bool $is_team
 * @property CarbonImmutable $said_at
 * @property string $player_name
 * @property string $text
 * @property CarbonImmutable|null $hidden_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ServerChatLine extends Model
{
    use BelongsToBrand;
    use HasUlids;

    public const string IN = 'in';

    public const string OUT = 'out';

    public const string SOURCE_SERVER = 'server';

    public const string SOURCE_MATCH = 'match';

    protected $table = 'game_ops_minecraft_chat_lines';

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @var list<string> */
    protected $hidden = ['text'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'said_at' => 'immutable_datetime',
            'text' => 'encrypted',
            'is_team' => 'boolean',
            'hidden_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
