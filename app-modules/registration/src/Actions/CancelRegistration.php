<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Registration\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Registration\Actions\Concerns\ReleasesQuotas;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Exceptions\IllegalRegistrationStateTransitionException;
use Konventix\Registration\Models\Registration;

/**
 * Cancels the contractual act, by organizer or registrant (ADR-0005, SPEC.md
 * "Owns" — "cancellation and withdrawal"). Legal from any state before
 * `Rejected`/`Cancelled` — including `Confirmed`, unlike `RejectRegistration`
 * which only ever runs pre-confirmation. Releases the quota units the
 * registration held and emits `RegistrationCancelled`.
 *
 * `$cancelledByUserId` is nullable because ADR-0057 point 4 introduced a
 * cancellation with no human behind it: the `commerce:cancel-unpaid-reversals`
 * sweep cancels the order when the repayment deadline passes, `OrderCancelled`
 * carries `cancelledByUserId: null` to say so, and
 * `Listeners\CancelRegistrationOnOrderUndone` passes that through. Null is
 * recorded as null — `registrations.cancelled_by_user_id` has always been
 * nullable — rather than attributed to a synthetic system user, so the audit
 * column never claims a person acted who did not.
 */
final class CancelRegistration implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use ReleasesQuotas;

    /**
     * The states a cancellation may legally start from. Public because a
     * caller that must not *throw* on an already-cancelled registration —
     * `CancelRegistrationForUndoneOrder`, replaying a Commerce event — asks
     * this set rather than restating it and drifting from it.
     *
     * @var list<RegistrationStatus>
     */
    public const array LEGAL_FROM_STATES = [
        RegistrationStatus::Submitted,
        RegistrationStatus::Approved,
        RegistrationStatus::Confirmed,
    ];

    public static function capability(): BackedEnum
    {
        return Permission::CancelRegistrations;
    }

    /**
     * An organiser inside the console scope of the registration's brand, or
     * a system actor (addendum §2.2, R11). The cascades —
     * `CancelRegistrationForUndoneOrder`, `CancelPendingRegistrationForCart`
     * — run it with `->handle()` inside their own dispatch; no console route
     * cancels yet.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Registration $registration, ?string $cancelledByUserId, string $reasonCode): Registration
    {
        return DB::transaction(function () use ($registration, $cancelledByUserId, $reasonCode): Registration {
            $this->guardTransition($registration);

            $this->releaseQuotas($registration);

            $registration->forceFill([
                'status' => RegistrationStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by_user_id' => $cancelledByUserId,
                'reason_code' => $reasonCode,
                // ADR-0071: nothing is awaited any more.
                'settlement_deferred_via' => null,
                'settlement_deferred_due_on' => null,
            ])->save();

            event(new RegistrationCancelled(
                registrationId: $registration->id,
                cancelledByUserId: $cancelledByUserId,
                reasonCode: $reasonCode,
                cancelledAt: $registration->cancelled_at->toIso8601String(),
            ));

            return $registration->refresh();
        });
    }

    private function guardTransition(Registration $registration): void
    {
        if (! in_array($registration->status, self::LEGAL_FROM_STATES, true)) {
            throw IllegalRegistrationStateTransitionException::forTransition($registration, RegistrationStatus::Cancelled);
        }
    }
}
