<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Events\ClaimLinkIssued;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Admission\Support\AdmissionLocks;
use Konventix\Admission\Support\EventClosing;
use Konventix\Admission\Tokens\ClaimLinkUrl;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use RuntimeException;

/**
 * Mints a claim link for a holder-less admission (ADR-0032).
 *
 * The signed URL's expiry (`Tokens\ClaimLinkUrl`) is the link row's own `expires_at`, exactly as
 * Registration's waitlist offer does it — passing the domain object's
 * timestamp to `temporarySignedRoute` means the signature and the business
 * rule cannot drift apart and disagree about when the offer closed.
 *
 * Re-issuing supersedes: the previous live link is revoked in the same
 * transaction. Otherwise a partial unique index would simply reject the
 * second call, and an organizer re-sending a lost link would be stuck. It
 * also means a forwarded old link stops working the moment a new one is sent,
 * which is the behaviour someone re-sending a link expects.
 *
 * A locked admission (ADR-0085) is refused with `AdmissionLockedException`
 * before a link exists, and so is one of an event that is over (D-ADM-10,
 * ADR-0092): `EventClosedException`. Only the buyer and the demo seeder issue
 * a link, so unlike the holder Actions this one has no operator path to spare.
 *
 * ADR-0015 step 2 (addendum §3.2): `Capability::Authenticated`, and only the
 * admission's buyer may issue (a system actor too — the demo seeder).
 */
final class IssueAdmissionClaimLink implements AuthorizesRows, AuthorizingAction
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

        $admission = $arguments[0] ?? $arguments['admission'] ?? null;

        return $actor->type === ActorType::User
            && $admission instanceof Admission
            && $admission->buyer_user_id !== null
            && $admission->buyer_user_id === $actor->id;
    }

    public function handle(Admission $admission, ?string $intendedEmail = null): AdmissionClaimLink
    {
        return DB::transaction(function () use ($admission, $intendedEmail): AdmissionClaimLink {
            // ADR-0085: a locked ticket is not offered to anybody. No row
            // lock here: a lock is only ever written for a held ticket, which
            // `guardClaimable()` refuses anyway, and `ClaimAdmission` takes
            // the link before the admission — locking the admission first
            // here would invite a deadlock with a claim of the old link.
            AdmissionLocks::refuseHolderChange($admission);

            // D-ADM-10, ADR-0092: nobody is invited to a ticket of an event
            // that is over. Read without the row lock for the same reason,
            // and because a closing is one-way.
            EventClosing::refuseSelfService($admission);

            $this->guardClaimable($admission);

            AdmissionClaimLink::withoutBrandScope()
                ->where('brand_id', $admission->brand_id)
                ->where('admission_id', $admission->id)
                ->whereNull('claimed_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            $link = new AdmissionClaimLink([
                'admission_id' => $admission->id,
                'intended_email' => $intendedEmail,
                'expires_at' => now()->addHours(ClaimLinkUrl::LIFETIME_HOURS),
            ]);
            // brand_id from the admission, not ambient context (ADR-0010).
            $link->forceFill(['brand_id' => $admission->brand_id])->save();

            event(new ClaimLinkIssued(
                linkId: $link->id,
                admissionId: $admission->id,
                brandId: $admission->brand_id,
                bound: $intendedEmail !== null,
            ));

            return $link;
        });
    }

    private function guardClaimable(Admission $admission): void
    {
        if ($admission->holder_user_id !== null) {
            throw new RuntimeException(sprintf(
                'Admission [%s] already has a holder; claiming is for holder-less placeholders. '
                .'Reassignment is a different, capability-gated act.',
                $admission->id,
            ));
        }

        if (! in_array($admission->state, [AdmissionState::Issued, AdmissionState::Assigned], true)) {
            throw new RuntimeException(sprintf(
                'Admission [%s] is %s and cannot be claimed.',
                $admission->id,
                $admission->state->value,
            ));
        }
    }
}
