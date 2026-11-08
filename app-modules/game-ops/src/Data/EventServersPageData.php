<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The player's "Servers" page of one event (#760, D-GOP-19). `servers` and
 * `matchServers` are empty unless `hasTicket`: somebody without a live
 * ticket is told the page needs one and gets no address, no name, nothing.
 * The same shape is the JSON the page polls (`feedUrl`) to refresh the live
 * status without a reload.
 */
#[TypeScript]
final class EventServersPageData extends Data
{
    /**
     * @param  list<PlayerServerData>  $servers
     * @param  list<PlayerMatchServerData>  $matchServers
     */
    public function __construct(
        public readonly string $eventName,
        public readonly string $eventSlug,
        public readonly bool $signedIn,
        public readonly bool $hasTicket,
        public readonly array $servers,
        public readonly array $matchServers,
        public readonly string $feedUrl,
        public readonly ?int $pollSeconds,
    ) {}
}
