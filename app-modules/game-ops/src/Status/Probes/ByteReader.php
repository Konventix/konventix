<?php

declare(strict_types=1);

namespace Konventix\GameOps\Status\Probes;

use RuntimeException;

/**
 * A bounds-checked cursor over a server's answer. Every read past the end
 * throws `RuntimeException`, which the probes turn into "invalid answer": a
 * truncated or hostile packet can never read outside its own bytes.
 */
final class ByteReader
{
    private int $offset = 0;

    public function __construct(private readonly string $bytes, int $offset = 0)
    {
        $this->offset = $offset;
    }

    /** @phpstan-impure */
    public function byte(): int
    {
        if ($this->offset >= strlen($this->bytes)) {
            throw new RuntimeException('Read past the end of the packet.');
        }

        return ord($this->bytes[$this->offset++]);
    }

    /** @phpstan-impure */
    public function bytes(int $count): string
    {
        if ($this->offset + $count > strlen($this->bytes)) {
            throw new RuntimeException('Read past the end of the packet.');
        }

        $value = substr($this->bytes, $this->offset, $count);
        $this->offset += $count;

        return $value;
    }

    /** @phpstan-impure */
    public function shortLe(): int
    {
        return $this->byte() | ($this->byte() << 8);
    }

    /** A NUL-terminated string. */
    /** @phpstan-impure */
    public function cString(): string
    {
        $end = strpos($this->bytes, "\0", $this->offset);

        if ($end === false) {
            throw new RuntimeException('Unterminated string.');
        }

        $value = substr($this->bytes, $this->offset, $end - $this->offset);
        $this->offset = $end + 1;

        return $value;
    }
}
