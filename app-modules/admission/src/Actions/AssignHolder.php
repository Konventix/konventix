<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\AdmissionHolderAssigned;
use Konventix\Admission\Exceptions\HolderChangeRefusedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Permissions\PermissionHolders;

/**
 * Names the holder of a holder-less admission without a claim link (#292
 * §4.1): the buyer saying "this one is mine", or an organizer naming
 * somebody at the desk (#16 point 3, `Permission::AssignHolder`).
 *
 * The guard is `ClaimAdmission`'s — no holder yet, state `issued` or
 * `assigned` — re-checked under the row lock, so a claim link redeemed in
 * the same instant loses cleanly to whichever transaction commits first.
 * A live claim link is revoked in the same transaction: a named admission
 * has nothing left to claim, and a link still circulating would otherwise
 * 410 confusingly rather than simply not exist.
 *
 * The manager's controller only ever passes the manager's own id as the
 * holder (§12 point 4): naming a third person without their consent is
 * what the invite exists for. The Action itself does not enforce that —
 * an operator legitimately names other people — so the restriction lives
 * where the manager's request is translated, not here.
 *
 * ADR-0015 step 2 (R8): two kinds of authority, one Action. The capability
 * is `Capability::Authenticated`; `authorize()` holds the rule
 * `Concerns\GuardsHolderActor` carried — the buyer by ownership, or a
 * person holding `admission.assign-holder` for the admission's brand — and
 * demands that `$actorUserId` is the actor's own id. `handle()` keeps
 * checking the same rule, so a direct call refuses as it always did.
 */
final class AssignHolder implements AuthorizesRows, AuthorizingAction
{
    public const string ACTOR_MANAGER = 'manager';

    public const string ACTOR_OPERATOR = 'operator';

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
        $actorType = $arguments[2] ?? $arguments['actorType'] ?? null;
        $actorUserId = $arguments[3] ?? $arguments['actorUserId'] ?? null;

        return $actor->type === ActorType::User
            && is_string($actorUserId)
            && $actorUserId === $actor->id
            && $admission instanceof Admission
            && is_string($actorType)
            && $this->refusal($admission, $actorType, $actorUserId) === null;
    }

    public function handle(Admission $admission, string $holderUserId, string $actorType, ?string $actorUserId): Admission
    {
        $refusal = $this->refusal($admission, $actorType, $actorUserId);

        if ($refusal !== null) {
            throw new AuthorizationException($refusal);
        }

        return DB::transaction(function () use ($admission, $holderUserId): Admission {
            /** @var Admission $locked */
            $locked = Admission::withoutBrandScope()
                ->whereKey($admission->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->holder_user_id !== null) {
                throw HolderChangeRefusedException::alreadyHeld();
            }

            if (! in_array($locked->state, [AdmissionState::Issued, AdmissionState::Assigned], true)) {
                throw HolderChangeRefusedException::notInAssignableState();
            }

            AdmissionClaimLink::withoutBrandScope()
                ->where('brand_id', $locked->brand_id)
                ->where('admission_id', $locked->id)
                ->whereNull('claimed_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            $locked->forceFill([
                'holder_user_id' => $holderUserId,
                'state' => AdmissionState::Assigned,
            ])->save();

            event(new AdmissionHolderAssigned(
                admissionId: $locked->id,
                registrationId: $locked->registration_id,
                eventId: $locked->event_id,
                brandId: $locked->brand_id,
                holderUserId: $holderUserId,
                viaClaimLink: false,
                assignedAt: now()->toIso8601String(),
            ));

            return $locked->refresh();
        });
    }

    /**
     * Who may name a holder (#292 §3, #16 point 3): the **manager** — the
     * registrant who bought it, `admissions.buyer_user_id` — by ownership,
     * or an **operator** by capability, checked through Platform's
     * `PermissionHolders` so this module imports no User model (ADR-0004).
     * Null when allowed, else why not.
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
                : app(PermissionHolders::class)->userIdsWithPermission($admission->brand_id, Permission::AssignHolder->value);

            return $actorUserId !== null && in_array($actorUserId, $holders, true)
                ? null
                : sprintf('Changing a holder at the desk needs %s.', Permission::AssignHolder->value);
        }

        return "Unknown actor type [{$actorType}].";
    }
}
