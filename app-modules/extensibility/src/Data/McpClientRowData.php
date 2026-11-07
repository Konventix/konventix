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
 * One registered MCP client on the operator's list: where it sends people back
 * to, how many people use it, whether it is blocked and when it was last used.
 */
#[TypeScript]
final class McpClientRowData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $redirectHost,
        public readonly int $people,
        public readonly bool $blocked,
        public readonly ?string $lastUsedAt,
    ) {}

    public static function ofModel(McpClient $client): self
    {
        $used = $client->getAttribute('last_used_at');

        return new self(
            (string) $client->getKey(),
            $client->name,
            RedirectUriPolicy::host($client->redirect_uris[0] ?? ''),
            (int) $client->getAttribute('people'),
            $client->revoked,
            $used === null ? null : Carbon::parse($used)->utc()->toIso8601String(),
        );
    }
}
