<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\RowAwaiting;
use Konventix\Resources\Models\ResourceClaim;

/**
 * What a row ticket's registration is still waiting for, written onto its claim
 * (#614, design §8; `resource_claims.awaiting`, `awaiting_since`,
 * `settlement_due_on`): the one writer of the projection after the checkout's
 * hold has set its first state. `ProjectRowClaimAwaiting` calls it on
 * Registration's approval, deferral and confirmation events.
 *
 * `$awaiting` names the reason (with the instant it began and, for a bank
 * transfer, the due day), or null to clear — then `$onlyWhile` narrows the clear
 * to claims waiting for that reason (an approval ends only `approval`; a
 * confirmation ends whatever there is). It finds the registration's row claim by
 * the registration's id (a global ULID; `$brandId` narrows it when the event
 * names one) and never touches a `released` one. It only *shows* an open payment:
 * it releases nothing, because an unpaid deferral ends by an operator's hand
 * (ADR-0071 point 7, D-RES-10).
 *
 * An inner Action (ADR-0015 step 3): dispatched by the listener as the claim
 * fulfilment's system actor, no person may. Query-builder write, so no model
 * event fires; the lists read the columns directly and nothing caches them.
 */
final class SetRowClaimAwaiting implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    /**
     * @return int how many claims changed
     */
    public function handle(string $registrationId, ?string $brandId, ?RowAwaiting $awaiting, ?string $since = null, ?string $dueOn = null, ?RowAwaiting $onlyWhile = null): int
    {
        /** @var Builder<ResourceClaim> $claims */
        $claims = ResourceClaim::withoutBrandScope()
            ->when($brandId !== null, static fn (Builder $query) => $query->where('brand_id', $brandId))
            ->where('registration_id', $registrationId)
            ->whereNull('amendment_id')
            ->whereNotNull('row_seats_min')
            ->where('state', '!=', ClaimState::Released->value);

        if ($awaiting === null) {
            return $claims
                ->when($onlyWhile !== null, static fn (Builder $query) => $query->where('awaiting', $onlyWhile?->value))
                ->whereNotNull('awaiting')
                ->update(['awaiting' => null, 'awaiting_since' => null, 'settlement_due_on' => null]);
        }

        return $claims->update([
            'awaiting' => $awaiting->value,
            'awaiting_since' => $since ?? now()->utc()->format('Y-m-d H:i:s'),
            // Only a transfer has a day; the entrance and an invoice carry none.
            'settlement_due_on' => $awaiting === RowAwaiting::BankTransfer ? $dueOn : null,
        ]);
    }
}
