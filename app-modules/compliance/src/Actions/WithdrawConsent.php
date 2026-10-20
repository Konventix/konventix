<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Events\ConsentWithdrawalRequested;
use Konventix\Compliance\Events\ConsentWithdrawn;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Models\Scopes\BrandScope;

/**
 * Withdraws a previously granted Consent where the policy's lawful basis
 * permits self-service, and opens a DataSubjectRequest instead where it does
 * not (ADR-0050 §7/§8): Art. 7(3) makes withdrawing consent as easy as
 * giving it, but that only applies where the basis really is consent — a
 * contract or legitimate-interest basis makes leaving it something the
 * operator decides on, not a button.
 *
 * Withdrawal itself is a soft marker (`withdrawn_at`), never a delete: the
 * record that consent was once granted, and when it stopped being valid, is
 * itself the audit-relevant fact.
 */
final class WithdrawConsent implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /** Step 5 (R62): only the person who agreed withdraws through this path. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $consent = $arguments[0] ?? null;

        return $actor->type === ActorType::System
            || ($actor->type === ActorType::User && $consent instanceof Consent && (string) $consent->subject_id === $actor->id);
    }

    public function __construct(private readonly OpenSubjectRequest $openSubjectRequest) {}

    public function __invoke(Consent $consent, ?CarbonInterface $withdrawnAt = null): Consent|DataSubjectRequest
    {
        // Escapes BrandScope: an operator-wide policy's version carries no
        // `brand_id` (#76), so the scoped relation load comes back null on
        // the very brand host that recorded the consent
        // (.ai/rules/app-modules-src.md) — same reason
        // `withdrawImmediately()` below escapes it for the admin host.
        $consent->loadMissing(['policyVersion' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)]);

        if (! $consent->policyVersion->lawful_basis->allowsSelfServiceWithdrawal()) {
            // Idempotence: a second withdraw attempt while one is already
            // open for this consent must not open a duplicate — it hands
            // back the request already awaiting the operator's decision.
            $existing = DataSubjectRequest::query()
                ->where('consent_id', $consent->getKey())
                ->where('type', DataSubjectRequestType::ConsentWithdrawal)
                ->whereIn('state', [DataSubjectRequestState::Received, DataSubjectRequestState::InProgress])
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $request = ($this->openSubjectRequest)(
                SubjectRef::forUser($consent->subject_id),
                DataSubjectRequestType::ConsentWithdrawal,
                null,
                $consent->brand_id,
                $consent->getKey(),
            );

            event(new ConsentWithdrawalRequested(
                requestId: $request->getKey(),
                consentId: $consent->getKey(),
                subjectId: $consent->subject_id,
                policyId: $consent->policyVersion->policy_id,
            ));

            return $request;
        }

        return $this->withdrawImmediately($consent, $withdrawnAt);
    }

    /**
     * The withdrawal write itself: the soft marker plus ConsentWithdrawn.
     * Never re-enters the lawful-basis guard above — shared by the
     * self-service path once it has passed the guard, and by
     * ApproveConsentWithdrawal, where the operator's acceptance is already
     * the authority to withdraw regardless of basis.
     *
     * ApproveConsentWithdrawal calls this from the operator admin host,
     * where BrandScope hardens to zero rows (ADR-0029) — PolicyVersion is
     * brand-owned too, so loading it back has to escape the scope on this
     * relation explicitly (.ai/rules/app-modules-src.md) or it comes back
     * null even though the row exists.
     *
     * Since #192 a version can hold one live row per order. Withdrawing
     * agreement to a text withdraws all of them in that brand, because "no
     * longer agreed" has to hold for the gate (`OutstandingConsents` asks
     * whether *any* live row exists), and withdrawal per order is not a
     * thing (#192 scope).
     */
    public function withdrawImmediately(Consent $consent, ?CarbonInterface $withdrawnAt = null): Consent
    {
        return DB::transaction(function () use ($consent, $withdrawnAt): Consent {
            $withdrawnAt ??= now();

            $siblings = Consent::withoutBrandScope()
                ->where('brand_id', $consent->brand_id)
                ->where('subject_id', $consent->subject_id)
                ->where('policy_version_id', $consent->policy_version_id)
                ->whereNull('withdrawn_at')
                ->whereKeyNot($consent->getKey())
                ->get();

            $consent->loadMissing(['policyVersion' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)]);
            $policyId = $consent->policyVersion->policy_id;

            // Each row is its own evidence, so each gets its own event (today
            // consumed by the metrics listener only).
            foreach ([$consent, ...$siblings] as $row) {
                $row->forceFill(['withdrawn_at' => $withdrawnAt])->save();

                event(new ConsentWithdrawn(
                    consentId: $row->id,
                    subjectId: $row->subject_id,
                    policyId: $policyId,
                    withdrawnAt: $withdrawnAt->toIso8601String(),
                    brandId: $row->brand_id,
                ));
            }

            return $consent;
        });
    }
}
