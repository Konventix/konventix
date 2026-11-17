<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Konventix\GameOps\Database\Factories\DeploymentFactory;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One server a session used (spec §4.5). A Spawnpoint lease or a hand-run
 * server; `manual_secrets` is the only place a credential is ever stored,
 * encrypted, and it is wiped on release (spec §8.3). `static_server_id` names
 * the catalogue server a manual deployment was copied from (B12).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $match_session_id
 * @property DeploymentProvider $provider
 * @property int $attempt
 * @property string|null $lease_id
 * @property int $lease_misses
 * @property DeploymentState $state
 * @property string|null $host
 * @property int|null $port
 * @property int|null $tv_port
 * @property string|null $static_server_id
 * @property array{rcon_password?: string, server_password?: string|null}|null $manual_secrets
 * @property CarbonImmutable|null $allocated_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $released_at
 * @property string|null $failure_detail
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Deployment extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<DeploymentFactory> */
    use HasFactory, HasUlids;

    protected $table = 'game_ops_deployments';

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @var list<string> */
    protected $hidden = ['manual_secrets'];

    protected static function newFactory(): DeploymentFactory
    {
        return DeploymentFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => DeploymentProvider::class,
            'state' => DeploymentState::class,
            'attempt' => 'integer',
            'lease_misses' => 'integer',
            'port' => 'integer',
            'tv_port' => 'integer',
            'manual_secrets' => 'encrypted:array',
            'allocated_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<MatchSession, $this>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(MatchSession::class, 'match_session_id');
    }
}
