<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\Compliance\Actions\Concerns\ActsForTheOperator;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The operator's acceptance of a ConsentWithdrawal request (ADR-0050 §7/§8,
 * controller ruling 1): withdraws the named Consent through the same write
 * WithdrawConsent's self-service path uses, without re-entering the
 * lawful-basis guard — the operator's decision to accept *is* the authority
 * to withdraw here, regardless of the policy's basis — and closes the
 * request as Fulfilled.
 *
 * `Consent::withoutBrandScope()` is required: this action runs from the
 * operator admin host, where BrandScope hardens to zero rows (ADR-0029,
 * .ai/rules/app-modules-src.md).
 */
final class ApproveConsentWithdrawal implements AuthorizesRows, AuthorizingAction
{
    use ActsForTheOperator;

    public static function capability(): BackedEnum
    {
        return Permission::HandleSubjectRequests;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActForTheOperator($actor);
    }

    public function __construct(private readonly WithdrawConsent $withdrawConsent) {}

    public function __invoke(DataSubjectRequest $request): DataSubjectRequest
    {
        if ($request->type !== DataSubjectRequestType::ConsentWithdrawal) {
            throw new InvalidArgumentException('Only a ConsentWithdrawal request can be accepted this way.');
        }

        if ($request->state === DataSubjectRequestState::Fulfilled) {
            return $request;
        }

        // A refused request has already been closed with a reason — the
        // operator's later decision must go through a fresh request, not
        // silently reopen and fulfil this one behind the refusal's back.
        if ($request->state === DataSubjectRequestState::Refused) {
            throw new InvalidArgumentException('A refused withdrawal request cannot be accepted.');
        }

        return DB::transaction(function () use ($request): DataSubjectRequest {
            /** @var Consent $consent */
            $consent = Consent::withoutBrandScope()->findOrFail($request->consent_id);

            if (! $consent->isWithdrawn()) {
                $this->withdrawConsent->withdrawImmediately($consent);
            }

            $request->forceFill([
                'state' => DataSubjectRequestState::Fulfilled,
                'closed_at' => now(),
            ])->save();

            return $request;
        });
    }
}
