<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\GameOps\Database\Factories\StaticServerFactory;
use Konventix\GameOps\Enums\ClientVersionMode;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Servers\ClientVersion;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One hand-run server in a brand's catalogue (spec B12). The desk picks it
 * when it attaches a manual server; `AttachManualServer` copies the address
 * and the secrets onto the deployment, so the browser never holds them.
 * `game_id` null means any game. `kind` is CS2 or Minecraft Java (#760): a
 * Minecraft entry is only registered here, nothing starts or configures it.
 * `is_fun_server` (D-GOP-27) marks a CS2 server whose own chat Konventix reads
 * through an HTTP log address: it is never offered to the tournament desk. It is assigned to events through `StaticServerEvent` and shown to players
 * only while `is_visible`. `secrets` is the only place the RCON and
 * join passwords are stored, encrypted, and is hidden: a stray `toArray()`,
 * a JSON response or a log context never carries it.
 *
 * @property string $id
 * @property string $brand_id
 * @property string|null $game_id
 * @property string $name
 * @property ServerKind $kind
 * @property string $host
 * @property int $port
 * @property int|null $tv_port
 * @property int|null $rcon_port
 * @property array{rcon_password?: string, server_password?: string}|null $secrets
 * @property bool $has_rcon_password
 * @property bool $has_server_password
 * @property bool $is_enabled
 * @property bool $is_visible
 * @property bool $is_fun_server
 * @property string|null $competition_id
 * @property ClientVersionMode $client_version_mode
 * @property string|null $client_version
 * @property string|null $chat_token_hash
 * @property CarbonImmutable|null $chat_token_rotated_at
 * @property CarbonImmutable|null $chat_last_line_at
 * @property string|null $chat_log_secret
 * @property CarbonImmutable|null $chat_log_registered_at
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

    /**
     * Not stored: the secrets (`rcon_password`, `server_password`) the last
     * `SaveStaticServer` dropped because the address moved (#763).
     *
     * @var list<string>
     */
    public array $secretsDropped = [];

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @var list<string> */
    protected $hidden = ['secrets', 'chat_token_hash', 'chat_log_secret'];

    /**
     * `has_rcon_password` and `has_server_password` are the presence of each
     * secret kept beside the encrypted blob, so a list can say "set" without
     * decrypting every row. They are written here, on every save that
     * touches the secrets, and nowhere else.
     */
    protected static function booted(): void
    {
        static::saving(function (self $server): void {
            if ($server->exists && ! $server->isDirty('secrets')) {
                return;
            }

            $server->has_rcon_password = $server->hasSecret('rcon_password');
            $server->has_server_password = $server->hasSecret('server_password');
        });
    }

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

    /**
     * The client version players need here (D-GOP-26): this server's own
     * override, else the game's setting passed in (a Minecraft server may
     * name a game just for this), else latest.
     */
    public function clientVersion(?string $gameVersion): ClientVersion
    {
        return ClientVersion::resolve($this->client_version_mode, $this->client_version, $gameVersion);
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
            'kind' => ServerKind::class,
            'client_version_mode' => ClientVersionMode::class,
            'tv_port' => 'integer',
            'rcon_port' => 'integer',
            'secrets' => 'encrypted:array',
            'has_rcon_password' => 'boolean',
            'has_server_password' => 'boolean',
            'is_enabled' => 'boolean',
            'is_visible' => 'boolean',
            'is_fun_server' => 'boolean',
            'chat_log_secret' => 'encrypted',
            'chat_log_registered_at' => 'immutable_datetime',
            'chat_token_rotated_at' => 'immutable_datetime',
            'chat_last_line_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
