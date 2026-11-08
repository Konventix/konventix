<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An event in the catalogue server dialog's assignment list (#760). GameOps
 * keeps no event projection for the console: the options are the console's
 * own event list (`ConsoleEventSources`).
 */
#[TypeScript]
final class ServerEventOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
        public readonly string $name,
    ) {}

    /**
     * @param  list<array{id: string, name: string, brandId: string}>  $events
     * @return list<self>
     */
    public static function ofEvents(array $events): array
    {
        return array_map(static fn (array $event): self => new self($event['id'], $event['brandId'], $event['name']), $events);
    }
}
