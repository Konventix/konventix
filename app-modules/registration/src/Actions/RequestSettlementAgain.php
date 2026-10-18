<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use BackedEnum;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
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
 *
 * Authority is ownership (addendum §2.2): the registrant asks for their own
 * payable. Whether anything is owed is `owesAgain()`, a business answer the
 * "pay now" button reads too (R3) — asking with nothing owed answers
 * `false`, never a refusal.
 */
final class RequestSettlementAgain implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $registration = $arguments['registration'] ?? $arguments[0] ?? null;

        return $actor->type === ActorType::User
            && $registration instanceof Registration
            && $registration->registrant_user_id === $actor->id;
    }

    public function __construct(private readonly RequestSettlement $requestSettlement) {}

    /**
     * Whether this registration owes its payable again: confirmed, payment
     * pending, the payable lapsed, and the type settles instantly. The one
     * rule `handle()` applies and `MyRegistrationsController::show()` reads.
     */
    public static function owesAgain(Registration $registration, ?RegistrationType $type): bool
    {
        return $registration->status === RegistrationStatus::Confirmed
            && $registration->payment_status === PaymentStatus::Pending
            && $registration->payable_lapsed_at !== null
            && $type?->settlement === RegistrationSettlement::Instant;
    }

    public function handle(Registration $registration): bool
    {
        $type = RegistrationType::withoutBrandScope()->find($registration->registration_type_id);

        if ($type === null || ! self::owesAgain($registration, $type)) {
            return false;
        }

        $this->requestSettlement->handle($registration, $type, requestKey: (string) Str::ulid(), payAgain: true);

        return true;
    }
}
