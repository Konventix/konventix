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
use Konventix\Registration\Events\RegistrationRejected;
use Konventix\Registration\Exceptions\IllegalRegistrationStateTransitionException;
use Konventix\Registration\Models\Registration;

/**
 * A reviewer rejects a submitted registration (ADR-0005, SPEC.md "Owns" —
 * "the approval workflow"). Releases the quota units the registration
 * consumed at submission time and emits `RegistrationRejected`.
 */
final class RejectRegistration implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use ReleasesQuotas;

    /**
     * @var list<RegistrationStatus>
     */
    private const array LEGAL_FROM_STATES = [
        RegistrationStatus::Submitted,
    ];

    public static function capability(): BackedEnum
    {
        return Permission::RejectRegistrations;
    }

    /**
     * A reviewer inside the console scope of the registration's brand
     * (addendum §2.2, R11). No console route rejects yet; the demo seeder
     * calls `handle()`.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Registration $registration, string $rejectedByUserId, string $reasonCode): Registration
    {
        return DB::transaction(function () use ($registration, $rejectedByUserId, $reasonCode): Registration {
            $this->guardTransition($registration);

            $this->releaseQuotas($registration);

            $registration->forceFill([
                'status' => RegistrationStatus::Rejected,
                'rejected_at' => now(),
                'rejected_by_user_id' => $rejectedByUserId,
                'reason_code' => $reasonCode,
            ])->save();

            event(new RegistrationRejected(
                registrationId: $registration->id,
                rejectedByUserId: $rejectedByUserId,
                reasonCode: $reasonCode,
                rejectedAt: $registration->rejected_at->toIso8601String(),
            ));

            return $registration->refresh();
        });
    }

    private function guardTransition(Registration $registration): void
    {
        if (! in_array($registration->status, self::LEGAL_FROM_STATES, true)) {
            throw IllegalRegistrationStateTransitionException::forTransition($registration, RegistrationStatus::Rejected);
        }
    }
}
