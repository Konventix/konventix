<?php

declare(strict_types=1);

namespace Konventix\Registration\Listeners;

use Konventix\Commerce\Events\OrderPaid;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Actions\RecordOrderPaidForRegistration;

/**
 * The trigger for `confirmation_gate: on_payment` (SPEC.md "Consumes" —
 * `OrderPaid`, ADR-0006): Registration learns payment outcomes from
 * Commerce's events, never from Commerce models. Registered in
 * `RegistrationServiceProvider::registerListeners()`.
 *
 * `Konventix\Commerce\Events\OrderPaid` is the one Commerce class this
 * module imports, allowed because events are the public contract between
 * modules (ADR-0004). Orders can settle things other than registrations
 * (`settles_type` is an open domain string), so anything that is not a
 * registration settlement is ignored here — including, since ADR-0047
 * (Task 11), `settles_type: 'cart'`: a cart order's registration lines are
 * `RecordPaymentOnOrderLineSettled`'s job, reached through
 * `OrderLineSettled` instead, so this guard already does the right thing
 * for it without a dedicated branch.
 *
 * Core module (never gated) — no `ShortCircuitsInactiveModule`, same
 * reasoning as Admission's listener.
 *
 * Dispatches as `registration:order-paid` (ADR-0015 step 2 §2.4); the dispatcher is
 * resolved in `handle()` (`.ai/rules/listeners.md`).
 */
final class RecordPaymentOnOrderPaid
{
    private const string SETTLES_REGISTRATION = 'registration';

    public function handle(OrderPaid $event): void
    {
        if ($event->settlesType !== self::SETTLES_REGISTRATION) {
            return;
        }

        app(ActionDispatcher::class)
            ->as(Actor::system('registration:order-paid'))
            ->dispatch(RecordOrderPaidForRegistration::class, registrationId: $event->settlesId, brandId: $event->brandId);
    }
}
