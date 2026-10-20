<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

/** One leaf part: its lower-case content type, raw headers and decoded body. */
final readonly class MimePart
{
    /**
     * @param  array<string, list<string>>  $headers
     */
    public function __construct(
        public string $contentType,
        public array $headers,
        public string $body,
    ) {}
}
