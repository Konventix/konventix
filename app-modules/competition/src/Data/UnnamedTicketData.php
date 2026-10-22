<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A ticket the signed-in person bought for an event and nobody is named on
 * yet, while they hold none of their own (D-CMP-49). The join form offers
 * "Dieses Ticket mir zuweisen" for it, which posts to Admission's own
 * `admission.holder.store` with `admissionId`; Admission decides.
 */
#[TypeScript]
final class UnnamedTicketData extends Data
{
    public function __construct(
        public readonly string $admissionId,
        public readonly string $eventName,
    ) {}
}
