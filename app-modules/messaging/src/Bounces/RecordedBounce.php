<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use Konventix\Messaging\Models\MailBounce;

/** `RecordBounce`'s answer: the row, and whether this call inserted it (else: a duplicate). */
final readonly class RecordedBounce
{
    public function __construct(
        public MailBounce $bounce,
        public bool $inserted,
    ) {}
}
