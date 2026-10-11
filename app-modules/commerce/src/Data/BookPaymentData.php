<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\PaymentMethod;
use Spatie\LaravelData\Attributes\Validation\DateFormat;
use Spatie\LaravelData\Attributes\Validation\Enum;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;

/**
 * The console's booking dialog (#359, `OrderAdminController::bookPayment()`):
 * how the money arrived, how much, on which day, the bank statement text and
 * a free note. The amount is a decimal string, never a float; the Action
 * checks it against the order's gross until partial payments exist (#35).
 *
 * Inbound only, so no `#[TypeScript]`: the dialog posts these fields and
 * reads its errors back under their own names.
 */
final class BookPaymentData extends Data
{
    public function __construct(
        #[Required, Enum(PaymentMethod::class)]
        public readonly PaymentMethod $method,

        #[Required, StringType, Regex('/^\d{1,10}(\.\d{1,2})?$/')]
        public readonly string $amount,

        /** A day in the brand's calendar (Y-m-d); the controller rules out the future. */
        #[Required, StringType, DateFormat('Y-m-d')]
        public readonly string $receivedOn,

        #[Nullable, StringType, Max(140)]
        public readonly ?string $reference = null,

        #[Nullable, StringType, Max(1000)]
        public readonly ?string $note = null,
    ) {}
}
