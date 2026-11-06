<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Data;

use Illuminate\Support\Carbon;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Extensibility\OAuth\RedirectUriPolicy;
use Konventix\Platform\Data\Concerns\OfModels;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An MCP client the signed-in person has connected, with when they connected
 * it and last used it.
 */
#[TypeScript]
final class ConnectedAppData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $redirectHost,
        public readonly ?string $connectedAt,
        public readonly ?string $lastUsedAt,
    ) {}

    public static function ofModel(McpClient $client): self
    {
        return new self(
            (string) $client->getKey(),
            $client->name,
            RedirectUriPolicy::host($client->redirect_uris[0] ?? ''),
            self::instant($client->getAttribute('connected_at')),
            self::instant($client->getAttribute('last_used_at')),
        );
    }

    private static function instant(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->utc()->toIso8601String();
    }
}
