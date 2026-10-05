<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\StaticServerUsage;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One server in the desk picker (spec B12): what to show, never a secret.
 * `hasRconPassword` false means the picker disables the entry (the attach
 * would be refused); `inUseBy` is the holder's "Team A vs Team B".
 */
#[TypeScript]
final class StaticServerOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $address,
        public readonly ?string $gameName,
        public readonly bool $inUse,
        public readonly ?string $inUseBy,
        public readonly bool $hasRconPassword,
    ) {}

    /**
     * From rows of `StaticServerOptionsQuery` (joined attributes read raw).
     *
     * @param  iterable<StaticServer>  $servers
     * @return list<self>
     */
    public static function ofModels(iterable $servers): array
    {
        $options = [];

        foreach ($servers as $server) {
            $attributes = $server->getAttributes();

            $options[] = new self(
                id: (string) $server->getKey(),
                name: $server->name,
                address: $server->host.':'.$server->port,
                gameName: isset($attributes['game_name']) ? (string) $attributes['game_name'] : null,
                inUse: isset($attributes['in_use_session_id']),
                inUseBy: StaticServerUsage::label($attributes['in_use_sides'] ?? null),
                hasRconPassword: $server->hasSecret('rcon_password'),
            );
        }

        return $options;
    }
}
