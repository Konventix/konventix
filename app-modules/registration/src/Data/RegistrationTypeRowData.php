<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Registration\Models\RegistrationType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the console's registration-type list. `price` is the declared
 * net unit amount, a decimal string, null for a free type.
 */
#[TypeScript]
final class RegistrationTypeRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $eventName,
        public readonly ?string $eventPageUrl,
        public readonly string $visibility,
        public readonly string $approval,
        public readonly string $settlement,
        public readonly string $confirmationGate,
        public readonly ?string $price,
        public readonly int $registrations,
    ) {}

    public static function ofType(RegistrationType $type, string $eventName, ?string $eventPageUrl): self
    {
        return new self(
            id: $type->getKey(),
            name: $type->name,
            eventName: $eventName,
            eventPageUrl: $eventPageUrl,
            visibility: $type->visibility->value,
            approval: $type->approval->value,
            settlement: $type->settlement->value,
            confirmationGate: $type->confirmation_gate->value,
            price: $type->price_declaration?->unitAmountNet,
            registrations: (int) $type->getAttribute('registrations_count'),
        );
    }
}
