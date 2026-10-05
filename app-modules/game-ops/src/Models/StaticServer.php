<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\GameOps\Database\Factories\StaticServerFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One hand-run server in a brand's catalogue (spec B12). The desk picks it
 * when it attaches a manual server; `AttachManualServer` copies the address
 * and the secrets onto the deployment, so the browser never holds them.
 * `game_id` null means any game. `secrets` is the only place the RCON and
 * join passwords are stored, encrypted, and is hidden: a stray `toArray()`,
 * a JSON response or a log context never carries it.
 *
 * @property string $id
 * @property string $brand_id
 * @property string|null $game_id
 * @property string $name
 * @property string $host
 * @property int $port
 * @property int|null $tv_port
 * @property array{rcon_password?: string, server_password?: string}|null $secrets
 * @property bool $is_enabled
 * @property string|null $notes
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class StaticServer extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<StaticServerFactory> */
    use HasFactory, HasUlids;

    protected $table = 'game_ops_static_servers';

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @var list<string> */
    protected $hidden = ['secrets'];

    /** One stored secret, or null when unset or blank. */
    public function secret(string $key): ?string
    {
        $value = ($this->secrets ?? [])[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function hasSecret(string $key): bool
    {
        return $this->secret($key) !== null;
    }

    protected static function newFactory(): StaticServerFactory
    {
        return StaticServerFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'tv_port' => 'integer',
            'secrets' => 'encrypted:array',
            'is_enabled' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
