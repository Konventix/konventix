<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use Carbon\CarbonImmutable;

/** One mail in the bounce folder, known by uid and size before its body is fetched (#562 §7.2). */
final readonly class InboxMessage
{
    public function __construct(
        public int $uid,
        public int $size,
        public ?CarbonImmutable $internalDate = null,
    ) {}
}
