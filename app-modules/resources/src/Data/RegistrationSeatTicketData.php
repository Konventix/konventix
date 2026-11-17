<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One live ticket of the registration for the console card's placement
 * dialog (#279): its id and the name of whoever holds it.
 */
#[TypeScript]
final class RegistrationSeatTicketData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $holderName,
        public readonly ?string $holderUsername,
    ) {}
}
