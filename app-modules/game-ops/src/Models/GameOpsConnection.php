<?php

declare(strict_types=1);

namespace Konventix\GameOps\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\GameOps\Database\Factories\GameOpsConnectionFactory;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A brand's connection to Spawnpoint or TMT2 (design §4.2, D-GOP-07): the
 * base URL and an encrypted array of secrets (ADR-0028's pattern). The keys
 * of `secrets` per kind are `ConnectionKind::secretKeys()`.
 *
 * `secrets` is hidden: a stray `toArray()`, a JSON response or a log
 * context never carries it. Read one value with `secret()`.
 *
 * @property string $id
 * @property string $brand_id
 * @property ConnectionKind $kind
 * @property string $base_url
 * @property array<string, string>|null $secrets
 * @property CarbonInterface|null $last_tested_at
 * @property string|null $last_test_outcome
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class GameOpsConnection extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<GameOpsConnectionFactory> */
    use HasFactory, HasUlids;

    protected $table = 'game_ops_connections';

    /**
     * @var list<string>
     */
    protected $hidden = ['secrets'];

    /** One stored value, or null when unset or blank. */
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
     * Changes whenever the base URL or a secret changes, for cache keys
     * (slice 3's token cache): a rotated password must not keep using the
     * token fetched with the old one. A keyed hash (the application key), so
     * the cache key reveals nothing and a short secret cannot be guessed
     * offline from a fingerprint that reached a log.
     */
    public function secretsFingerprint(): string
    {
        return hash_hmac('sha256', $this->base_url."\n".json_encode($this->secrets ?? [], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ConnectionKind::class,
            'secrets' => 'encrypted:array',
            'last_tested_at' => 'datetime',
        ];
    }

    protected static function newFactory(): GameOpsConnectionFactory
    {
        return GameOpsConnectionFactory::new();
    }
}
