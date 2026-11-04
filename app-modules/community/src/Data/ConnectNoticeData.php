<?php

declare(strict_types=1);

namespace Konventix\Community\Data;

use Spatie\LaravelData\Data;

/**
 * Payload of the Connect notices (#655): the other person as their handle
 * (ADR-0065, the name a stranger may see), and where to answer.
 */
final class ConnectNoticeData extends Data
{
    public function __construct(
        public readonly string $brandName,
        public readonly string $brandUrl,
        public readonly string $url,
        public readonly string $handle,
    ) {}
}
