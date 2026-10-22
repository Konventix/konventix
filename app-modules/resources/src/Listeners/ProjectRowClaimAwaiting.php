<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners;

use Carbon\CarbonImmutable;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Events\RegistrationApproved;
use Konventix\Registration\Events\RegistrationAwaitingDeferredSettlement;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Resources\Actions\SetRowClaimAwaiting;
use Konventix\Resources\Enums\RowAwaiting;
use Throwable;

/**
 * What a row ticket's registration is still waiting for, projected onto the
 * claim (#614, design §8; `resource_claims.awaiting`, `awaiting_since`,
 * `settlement_due_on`) so the organiser's list of pending row tickets never
 * asks Registration or Commerce (ADR-0004). `HoldRowForRegistration` writes the
 * first state at checkout (`approval`, or `invoice` for a hold with no clock);
 * these three handlers carry it on through `SetRowClaimAwaiting`:
 *
 * - `RegistrationApproved` ends `approval`. If the payer had chosen a
 *   deferral meanwhile, `RegistrationAwaitingDeferredSettlement` follows and
 *   names it; otherwise the payment is an ordinary online one, which the
 *   existing order sweeps end by themselves.
 * - `RegistrationAwaitingDeferredSettlement` names the unpaid deferral —
 *   `bank_transfer` with the day Commerce announced, `on_site` without one.
 *   Emitted once; a payer who switches provider later changes Registration's
 *   record, not this projection.
 * - `RegistrationConfirmed` ends everything: the money is booked, the tickets
 *   exist, and the claim is nobody's pending case any more.
 *
 * Ungated read-model upkeep: a registration with no row claim, or one already
 * `released`, changes nothing. It only ever *shows* an open payment — nothing
 * here releases a row, because an unpaid deferral ends by an operator's hand
 * (ADR-0071 point 7, D-RES-10). Registered after the fulfilment listeners, so a
 * claim they create for an imported registration exists when these run, and run
 * as their system actor: it is the same claim's bookkeeping.
 */
final class ProjectRowClaimAwaiting
{
    private const string ACTOR = 'resources:claim-fulfilment';

    public function handleApproved(RegistrationApproved $event): void
    {
        $this->set($event->registrationId, null, null, onlyWhile: RowAwaiting::Approval);
    }

    public function handleAwaitingDeferred(RegistrationAwaitingDeferredSettlement $event): void
    {
        $reason = RowAwaiting::ofProvider($event->provider);

        if ($reason === null) {
            return;
        }

        $this->set($event->registrationId, $event->brandId, $reason, $this->instant($event->awaitingSince), $event->dueOn);
    }

    public function handleConfirmed(RegistrationConfirmed $event): void
    {
        $this->set($event->registrationId, $event->brandId, null);
    }

    private function set(string $registrationId, ?string $brandId, ?RowAwaiting $awaiting, ?string $since = null, ?string $dueOn = null, ?RowAwaiting $onlyWhile = null): void
    {
        // Resolved inside the handler (.ai/rules/listeners.md).
        app(ActionDispatcher::class)->as(Actor::system(self::ACTOR))->dispatch(
            SetRowClaimAwaiting::class,
            registrationId: $registrationId,
            brandId: $brandId,
            awaiting: $awaiting,
            since: $since,
            dueOn: $dueOn,
            onlyWhile: $onlyWhile,
        );
    }

    /**
     * The announcement's instant as a UTC `timestamp` string, or now when the
     * payload's is not a date (it is, but a listener must not throw on it).
     */
    private function instant(string $iso): string
    {
        try {
            return CarbonImmutable::parse($iso)->utc()->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return now()->utc()->format('Y-m-d H:i:s');
        }
    }
}
