<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Konventix\GameOps\Enums\ServerKind;

/**
 * One thing to probe right now (D-GOP-20, #760): the contract between the
 * catalogue (`ServerTargets`) and the status poller. `sourceType` says where
 * the address came from, `sourceId` is that row's ULID, a catalogue server
 * (`static`) or a match server (`deployment`). Holds no secret.
 */
final readonly class ProbeTarget
{
    public const string STATIC = 'static';

    public const string DEPLOYMENT = 'deployment';

    /**
     * @param  'static'|'deployment'  $sourceType
     */
    public function __construct(
        public ServerKind $kind,
        public string $host,
        public int $port,
        public string $sourceType,
        public string $sourceId,
    ) {}

    /**
     * Two targets with the same key are the same socket: a manual deployment
     * copied from a catalogue server is one server, probed once.
     */
    public function addressKey(): string
    {
        return $this->kind->value.'|'.mb_strtolower($this->host).'|'.$this->port;
    }
}
