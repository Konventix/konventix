<?php

declare(strict_types=1);

namespace Konventix\Competition\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A match's game server as GameOps reported it (spec §9.4): the address and
 * password players connect with, and the session state the desk badge
 * shows. Written only by the GameOps consumers in `Listeners\`; read by the
 * desk, the hub card and the match page.
 *
 * `match_session_id`, `deployment_id` and `state_at` order GameOps' events:
 * `state_at` is the instant of the event that set `session_state`, and an
 * event older than it is a late or redelivered one the listeners skip;
 * `deployment_id` is the server the address belongs to, so a late
 * `DeploymentDestroyed` of an earlier server clears nothing.
 *
 * `session_state` is `live`, `unhealthy`, or one of GameOps' failure reasons
 * (`provisioning_failed`, `configure_failed`, `missing_game_accounts`,
 * `lease_expired`, `server_lost`, `handler_lost`) — a plain string, because the set is
 * GameOps' and Competition may not import its enum.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $match_id
 * @property string|null $match_session_id
 * @property string|null $deployment_id
 * @property string|null $connect_host
 * @property int|null $connect_port
 * @property int|null $tv_port
 * @property string|null $server_password
 * @property string|null $session_state
 * @property CarbonImmutable|null $live_at
 * @property CarbonImmutable|null $state_at
 */
class MatchServer extends Model
{
    use BelongsToBrand;
    use HasUlids;

    /**
     * GameOps' failure reasons, as `session_state` carries them.
     *
     * @var list<string>
     */
    public const array FAILURE_REASONS = [
        'provisioning_failed', 'configure_failed', 'missing_game_accounts',
        'lease_expired', 'server_lost', 'handler_lost',
    ];

    /**
     * The states that keep a match from being played however free its people
     * are (board design §8.4 point 3, #423): the failure reasons and
     * `unhealthy`. `live` and "no session" are not among them.
     *
     * @var list<string>
     */
    public const array FAILURE_STATES = [...self::FAILURE_REASONS, 'unhealthy'];

    protected $table = 'competition_match_servers';

    protected $fillable = [
        'match_id',
        'match_session_id',
        'deployment_id',
        'connect_host',
        'connect_port',
        'tv_port',
        'server_password',
        'session_state',
        'live_at',
        'state_at',
    ];

    /** @var list<string> */
    protected $hidden = ['server_password'];

    /**
     * Whether a `session_state` is one of {@see self::FAILURE_STATES}.
     */
    public static function isFailureState(?string $sessionState): bool
    {
        return $sessionState !== null && in_array($sessionState, self::FAILURE_STATES, true);
    }

    /**
     * Whether there is somewhere to connect to right now.
     */
    public function connectable(): bool
    {
        return $this->connect_host !== null && $this->connect_port !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'connect_port' => 'integer',
            'tv_port' => 'integer',
            'server_password' => 'encrypted',
            'live_at' => 'immutable_datetime',
            'state_at' => 'immutable_datetime',
        ];
    }
}
