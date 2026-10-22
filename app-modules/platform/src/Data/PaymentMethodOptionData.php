<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Pricing\PaymentMethodCatalogue;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One payment method a ticket type may enable, as
 * {@see PaymentMethodCatalogue} answers it (ADR-0091 point 5).
 *
 * `key` is one of `Pricing\PaymentMethodKeys::ALL`. `label` is the word the
 * type editor prints, in the asking person's language. `connected` says
 * whether the brand offers the method to a payer right now — a method that
 * is not may still be ticked and is offered once the brand connects it
 * (design §10, Q5). Invoice is not an account and is never `connected`.
 */
#[TypeScript]
final class PaymentMethodOptionData extends Data
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly bool $connected,
    ) {}
}
