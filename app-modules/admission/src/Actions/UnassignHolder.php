<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\AdmissionHolderUnassigned;
use Konventix\Admission\Exceptions\HolderChangeRefusedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Permissions\PermissionHolders;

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
 * ADR-0015 step 2 (R8): `Capability::Authenticated`; `authorize()` holds
 * the rule `Concerns\GuardsHolderActor` carried — the buyer, or a person
 * holding `admission.reassign-holder` for the admission's brand — and
 * demands that `$actorUserId` is the actor's own id. `handle()` keeps
 * checking the same rule, so a direct call refuses as it always did.
 */
final class UnassignHolder implements AuthorizesRows, AuthorizingAction
{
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
        if ($actor->type === ActorType::System) {
            return true;
        }

        $admission = $arguments[0] ?? $arguments['admission'] ?? null;
        $actorType = $arguments[1] ?? $arguments['actorType'] ?? null;
        $actorUserId = $arguments[2] ?? $arguments['actorUserId'] ?? null;

        return $actor->type === ActorType::User
            && is_string($actorUserId)
            && $actorUserId === $actor->id
            && $admission instanceof Admission
            && is_string($actorType)
            && $this->refusal($admission, $actorType, $actorUserId) === null;
    }

    public function handle(Admission $admission, string $actorType, ?string $actorUserId, string $reasonCode): Admission
    {
        $refusal = $this->refusal($admission, $actorType, $actorUserId);

        if ($refusal !== null) {
            throw new AuthorizationException($refusal);
        }

        return DB::transaction(function () use ($admission, $actorUserId, $reasonCode): Admission {
            /** @var Admission $locked */
            $locked = Admission::withoutBrandScope()
                ->whereKey($admission->getKey())
                ->lockForUpdate()
                ->firstOrFail();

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

    /**
     * Who may take a holder back (#292 §3, #16 point 3): the manager by
     * ownership, or an operator by `admission.reassign-holder`, checked
     * through Platform's `PermissionHolders` (ADR-0004). Null when allowed,
     * else why not.
     */
    private function refusal(Admission $admission, string $actorType, ?string $actorUserId): ?string
    {
        if ($actorType === self::ACTOR_MANAGER) {
            return $actorUserId !== null && $admission->buyer_user_id === $actorUserId
                ? null
                : 'This ticket belongs to another registration.';
        }

        if ($actorType === self::ACTOR_OPERATOR) {
            $holders = $actorUserId === null
                ? []
                : app(PermissionHolders::class)->userIdsWithPermission($admission->brand_id, Permission::ReassignHolder->value);

            return $actorUserId !== null && in_array($actorUserId, $holders, true)
                ? null
                : sprintf('Changing a holder at the desk needs %s.', Permission::ReassignHolder->value);
        }

        return "Unknown actor type [{$actorType}].";
    }
}
