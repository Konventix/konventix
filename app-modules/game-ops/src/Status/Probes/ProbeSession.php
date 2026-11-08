<?php

declare(strict_types=1);

namespace Konventix\GameOps\Status\Probes;

use Konventix\GameOps\Status\ProbeResult;

/**
 * One probe in flight on a non-blocking socket. `ProbeRound` watches many of
 * them in one `stream_select` loop, so a round costs the slowest timeout, not
 * the sum of them, and nothing here ever blocks: reads and writes happen only
 * when the socket said it is ready.
 */
abstract class ProbeSession
{
    /** @var resource|null */
    protected $stream;

    protected ?ProbeResult $result = null;

    /** @return resource|null */
    public function stream()
    {
        return $this->stream;
    }

    public function finished(): bool
    {
        return $this->result !== null;
    }

    public function result(): ?ProbeResult
    {
        return $this->result;
    }

    /** True while the session waits for the socket to accept a write. */
    public function wantsWrite(): bool
    {
        return false;
    }

    abstract public function readable(): void;

    public function writable(): void {}

    /** The deadline passed: whatever was gathered so far is the answer. */
    public function expire(): void
    {
        $this->result ??= $this->onExpire();
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }

        $this->stream = null;
    }

    protected function onExpire(): ProbeResult
    {
        return ProbeResult::failed(ProbeResult::FAILURE_TIMEOUT);
    }

    protected function finish(ProbeResult $result): void
    {
        $this->result ??= $result;
    }

    protected static function millisSince(float $startedAt): int
    {
        return max(0, (int) round((hrtime(true) / 1e6) - $startedAt));
    }

    protected static function nowMillis(): float
    {
        return hrtime(true) / 1e6;
    }

    /**
     * Brackets an IPv6 literal for a socket address.
     */
    protected static function address(string $ip, int $port): string
    {
        return (str_contains($ip, ':') ? '['.$ip.']' : $ip).':'.$port;
    }
}
