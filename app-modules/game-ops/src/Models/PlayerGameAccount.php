<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\GameOps\Database\Factories\PlayerGameAccountFactory;

/**
 * A provider account a person has linked, as far as GameOps needs it: the
 * SteamID64 TMT2 forces a player into their team with (design §4.3).
 * Projected by `Listeners\ProjectPlayerAccount`; not brand-scoped, because
 * accounts are operator-wide (ADR-0016).
 *
 * @property string $id
 * @property string $user_id
 * @property string $provider
 * @property string $provider_user_id
 * @property CarbonInterface|null $linked_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class PlayerGameAccount extends Model
{
    /** @use HasFactory<PlayerGameAccountFactory> */
    use HasFactory, HasUlids;

    protected $table = 'game_ops_player_accounts';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['linked_at' => 'datetime'];
    }

    protected static function newFactory(): PlayerGameAccountFactory
    {
        return PlayerGameAccountFactory::new();
    }
}
