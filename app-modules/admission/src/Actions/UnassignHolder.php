<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Actions\Concerns\AuthorizesHolderChange;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\AdmissionHolderUnassigned;
use Konventix\Admission\Exceptions\HolderChangeRefusedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Support\AdmissionLocks;
use Konventix\Admission\Support\EventClosing;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Takes an admission back from its holder (#292 §4.1, #73 "Umschreibung"):
 * the buyer, by ownership, or an organizer with `Permission::ReassignHolder`.
 *
 * Refused once the door has accepted the admission: a person who is
 * already inside cannot be un-named after the fact, and a reassignment
 * from that point on is a new admission's job. The seat is deliberately
 * left alone — Resources binds a place to the admission, not to the
 * person, and whoever is named next inherits it (§6.5). Reassignment is
 * this followed by `AssignHolder` or an invite: two events, never a silent
 * swap, so the audit reads what happened.
 *
 * Refused too while another module holds the ticket (ADR-0085,
 * `admission_locks`): `AdmissionLockedException` names what holds it. A
 * cancellation or refund is never refused this way — it revokes the
 * admission, which releases the lock (`ReleaseLocksOfRevokedAdmission`).
 *
 * The buyer's take-back is refused once the event is over (D-ADM-10,
 * ADR-0092): `EventClosedException`. The organiser at the desk
 * (`ACTOR_OPERATOR`) still takes a ticket back there.
 *
 * ADR-0015 step 2 (R8): `Capability::Authenticated`; `authorize()` holds
 * the rule `Concerns\GuardsHolderActor` carried — the buyer, or a person
 * holding `admission.reassign-holder` for the admission's brand — and
 * demands that `$actorUserId` is the actor's own id. `handle()` keeps
 * checking the same rule, so a direct call refuses as it always did.
 */
final class UnassignHolder implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesHolderChange;

    public const string ACTOR_MANAGER = 'manager';

    public const string ACTOR_OPERATOR = 'operator';

    public const string REASON_MANAGER = 'manager_unassigned';

    public const string REASON_DESK = 'desk_unassigned';

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayChangeHolder(
            $actor,
            $arguments[0] ?? $arguments['admission'] ?? null,
            $arguments[1] ?? $arguments['actorType'] ?? null,
            $arguments[2] ?? $arguments['actorUserId'] ?? null,
            Permission::ReassignHolder,
        );
    }

    public function handle(Admission $admission, string $actorType, ?string $actorUserId, string $reasonCode): Admission
    {
        $refusal = $this->holderChangeRefusal($admission, $actorType, $actorUserId, Permission::ReassignHolder);

        if ($refusal !== null) {
            throw new AuthorizationException($refusal);
        }

        return DB::transaction(function () use ($admission, $actorType, $actorUserId, $reasonCode): Admission {
            /** @var Admission $locked */
            $locked = Admission::withoutBrandScope()
                ->whereKey($admission->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // D-ADM-10, ADR-0092: self-service ends with the event. The
            // organiser's correction (`ACTOR_OPERATOR`) does not.
            if ($actorType === self::ACTOR_MANAGER) {
                EventClosing::refuseSelfService($locked);
            }

            // ADR-0085: another module's record rests on this ticket staying
            // with its holder. Asked under the row lock `LockAdmission` takes.
            AdmissionLocks::refuseHolderChange($locked);

            if ($locked->holder_user_id === null) {
                throw HolderChangeRefusedException::notHeld();
            }

            if ($locked->state === AdmissionState::Revoked) {
                throw HolderChangeRefusedException::notInAssignableState();
            }

            $checkedIn = CheckIn::withoutBrandScope()
                ->where('admission_id', $locked->id)
                ->standing()
                ->exists();

            if ($checkedIn) {
                throw HolderChangeRefusedException::checkedIn();
            }

            $previousHolder = $locked->holder_user_id;

            $locked->forceFill([
                'holder_user_id' => null,
                'state' => AdmissionState::Issued,
            ])->save();

            event(new AdmissionHolderUnassigned(
                admissionId: $locked->id,
                registrationId: $locked->registration_id,
                eventId: $locked->event_id,
                brandId: $locked->brand_id,
                previousHolderUserId: $previousHolder,
                unassignedByUserId: $actorUserId,
                reasonCode: $reasonCode,
                unassignedAt: now()->toIso8601String(),
            ));

            return $locked->refresh();
        });
    }
}
