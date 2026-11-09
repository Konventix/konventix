<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One line of a Minecraft server's chat in the console (D-GOP-21, #760):
 * `in` was said by a player (the plugin's webhook), `out` is a desk answer.
 * `text` is encrypted at rest and `$hidden` from serialisation, so a stray
 * `toArray()` never carries what somebody said. There is no user id by
 * design: the in-game name is all the plugin sends and nothing links it to
 * an account. Written only by `RecordMinecraftChatLines` and
 * `SayInMinecraftFromConsole`, pruned by `PruneMinecraftChatLines`.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $static_server_id
 * @property string $direction
 * @property CarbonImmutable $said_at
 * @property string $player_name
 * @property string $text
 * @property CarbonImmutable|null $hidden_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class MinecraftChatLine extends Model
{
    use BelongsToBrand;
    use HasUlids;

    public const string IN = 'in';

    public const string OUT = 'out';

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
            'hidden_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
