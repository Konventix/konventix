<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use Illuminate\Support\Str;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Settlement\RequestSettlement;

/**
 * ADR-0081 point 5 (D-SRO-05): a confirmed registration whose payable
 * lapsed asks for it again — a fresh request key, not bound to the sales
 * window (it was concluded inside it), the type's price for the current
 * quantity (nothing has been paid, so even an amended registration owes
 * the full current price). Commerce refuses a second payable
 * while one is live, so pressing twice is harmless.
 */
final class RequestSettlementAgain
{
    public function __construct(private readonly RequestSettlement $requestSettlement) {}

    public function handle(Registration $registration): bool
    {
        if ($registration->status !== RegistrationStatus::Confirmed
            || $registration->payment_status !== PaymentStatus::Pending
            || $registration->payable_lapsed_at === null) {
            return false;
        }

        $type = RegistrationType::withoutBrandScope()->find($registration->registration_type_id);

        if ($type === null || $type->settlement !== RegistrationSettlement::Instant) {
            return false;
        }

        $this->requestSettlement->handle($registration, $type, requestKey: (string) Str::ulid(), payAgain: true);

        return true;
    }
}
