<?php

declare(strict_types=1);

namespace Konventix\GameOps\Status;

/**
 * What one probe found. `failure` is null for an answering server and one of
 * the `FAILURE_*` outcomes otherwise; they are also the `outcome` label of the
 * probe counter, so keep the set small and fixed (ADR-0059). Never carries a
 * player name: the Minecraft player sample is not even decoded (D-GOP-24).
 */
final readonly class ProbeResult
{
    /** The port answered nothing in time. */
    public const string FAILURE_TIMEOUT = 'timeout';

    /** The connection was refused or reset (nothing listens there). */
    public const string FAILURE_REFUSED = 'refused';

    /** It answered, but not in the protocol, or too much. */
    public const string FAILURE_INVALID = 'invalid';

    /** The host did not resolve or points where probes may not go. */
    public const string FAILURE_BLOCKED = 'blocked';

    public function __construct(
        public bool $online,
        public ?int $players = null,
        public ?int $maxPlayers = null,
        public ?string $map = null,
        public ?string $version = null,
        public ?string $name = null,
        public ?int $latencyMs = null,
        public ?string $failure = null,
    ) {}

    public static function failed(string $failure): self
    {
        return new self(online: false, failure: $failure);
    }

    /** The label value for the probe counter. */
    public function outcome(): string
    {
        return $this->failure ?? 'online';
    }
}
