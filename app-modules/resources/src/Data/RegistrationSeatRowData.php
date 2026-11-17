<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One seat in the console's "Sitzplatz" card (#279): the booking the
 * actions address, where it sits and whose ticket it is.
 */
#[TypeScript]
final class RegistrationSeatRowData extends Data
{
    public function __construct(
        public readonly string $bookingId,
        public readonly string $ref,
        public readonly string $label,
        public readonly ?string $zone,
        public readonly ?string $admissionId,
        public readonly ?string $holderName,
        public readonly ?string $holderUsername,
    ) {}
}
