<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Models\EntranceSigningKey;
use Spatie\LaravelData\Attributes\MapOutputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

/**
 * One public key of the door app's key set (`GET /api/entrance/keys`): the
 * wire is snake_case, which the door app's offline verifier reads (ADR-0033).
 */
#[MapOutputName(SnakeCaseMapper::class)]
final class EntranceSigningKeyData extends Data
{
    public function __construct(
        public readonly string $kid,
        public readonly string $alg,
        public readonly string $publicKey,
        public readonly string $expiresAt,
    ) {}

    /**
     * @param  iterable<EntranceSigningKey>  $keys
     * @return list<self>
     */
    public static function ofKeys(iterable $keys): array
    {
        $rows = [];

        foreach ($keys as $key) {
            $rows[] = new self($key->kid, 'Ed25519', $key->public_key, $key->expires_at->toIso8601String());
        }

        return $rows;
    }
}
