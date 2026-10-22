<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Konventix\Admission\Events\AdmissionUnlocked;
use Konventix\Competition\Actions\RemoveLostTicketHolder;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Observability\Metrics;

/**
 * A ticket an entry rested on stopped holding (D-CMP-39, ADR-0085's
 * integration contract): Admission's `AdmissionUnlocked` for a lock this
 * module asked for, with reason `revoked` (the ticket ended) or `refused`
 * (the request named an admission that was no longer the person's valid
 * ticket). `released` is this module's own doing and is ignored; so is every
 * other origin's lock. `RemoveLostTicketHolder` decides what follows —
 * another valid ticket is locked instead, otherwise the member leaves — and
 * is idempotent on `competition_entry_tickets`, so a redelivery does
 * nothing.
 *
 * The reason values are matched as strings: Admission's
 * `Enums\AdmissionUnlockReason` is not part of the contract a module may
 * import (ADR-0004; only its `Events\` are).
 *
 * **Queued, after commit, three tries**, as ADR-0085 allows: the revocation
 * is committed when the event arrives, and a refund or a cancellation in
 * the console should not wait on, or fail with, a roster change here.
 * **Gated** on the brand the event names (ADR-0003), like every other
 * listener of this module that writes the field: a brand with tournaments
 * off keeps its entries as they are.
 *
 * Counted in `competition_ticket_losses_total{brand, outcome}` (ADR-0059).
 * Registered in `CompetitionServiceProvider::registerListeners()`; the
 * dispatcher, the gate and the metrics are resolved at call time
 * (.ai/rules/listeners.md).
 */
final class RemoveLostTicketHolders implements ShouldQueue
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public int $tries = 3;

    private const string ACTOR = 'competition:ticket-lost';

    /** ADR-0085's `AdmissionUnlocked::$reason` values that end a ticket for this module. */
    private const array LOST = ['revoked', 'refused'];

    public function handle(AdmissionUnlocked $event): void
    {
        if ($event->originModule !== 'competition' || ! in_array($event->reason, self::LOST, true)) {
            return;
        }

        if (! app(ModuleGate::class)->isActiveForBrand('competition', $event->brandId)) {
            return;
        }

        $outcome = app(ActionDispatcher::class)
            ->as(Actor::system(self::ACTOR))
            ->dispatch(RemoveLostTicketHolder::class, $event->brandId, $event->referenceId, $event->admissionId);

        if (is_string($outcome)) {
            app(Metrics::class)->increment('competition_ticket_losses_total', [
                'brand' => BrandSlugs::of($event->brandId),
                'outcome' => $outcome,
            ]);
        }
    }
}
