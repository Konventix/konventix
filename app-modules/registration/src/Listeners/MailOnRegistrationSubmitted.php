<?php

declare(strict_types=1);

namespace Konventix\Registration\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Sending\MessageAlreadyLogged;
use Konventix\Platform\Imports\ImportContext;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Registration\Data\RegistrationMailData;
use Konventix\Registration\Events\RegistrationSubmitted;
use Konventix\Registration\Listeners\Concerns\ComputesNextStepCode;
use Konventix\Registration\Mail\RegistrationMailer;
use Konventix\Registration\Models\Registration;
use Throwable;

/**
 * ADR-0048 point 3: Registration owns `RegistrationSubmitted`, so
 * Registration tells the registrant their submission arrived — and what
 * they still need to do (`registration.submitted`).
 *
 * Queued, after commit (0.24.2 A4b). The mail used to be composed and logged
 * (`messaging_messages` insert, recipient and locale reads) inside the submit
 * transaction. `$afterCommit` pushes the job only when the submission
 * commits, so a rolled-back submission sends nothing; the worker reads the
 * committed row, so `nextStep` sees the final state. `RegistrationSubmitted::$imported`
 * re-enters `ImportContext` so imported history is still logged as
 * `suppressed_import`. Constructor injection is the mailer only
 * (`.ai/rules/listeners.md`).
 */
final class MailOnRegistrationSubmitted implements ShouldQueue
{
    use ComputesNextStepCode;
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(private readonly RegistrationMailer $mailer) {}

    public function handle(RegistrationSubmitted $event): void
    {
        if ($event->imported) {
            app(ImportContext::class)->run(fn () => $this->deliver($event));

            return;
        }

        $this->deliver($event);
    }

    public function failed(RegistrationSubmitted $event, Throwable $exception): void
    {
        Log::error('registration.submitted mail lost after its retries.', [
            'registration_id' => $event->registrationId,
            'brand_id' => $event->brandId,
            'reason' => $exception->getMessage(),
        ]);
    }

    private function deliver(RegistrationSubmitted $event): void
    {
        // A retry after a throw past SendMessage's log row must not send twice.
        $correlationKey = "registration:{$event->registrationId}:submitted";

        if (app(MessageAlreadyLogged::class)->handle($event->brandId, $correlationKey, 'registration.submitted')) {
            return;
        }

        /** @var Registration|null $registration */
        $registration = Registration::withoutBrandScope()
            // BrandScope hardens to 1=0 on the admin host (`.ai/rules/app-modules-src.md`):
            // withoutBrandScope() on the parent query does not stop the
            // relation query from re-applying it to `RegistrationType`.
            ->with(['registrationType' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->find($event->registrationId);

        if ($registration === null) {
            return;
        }

        $nextStep = $this->nextStepCode($registration, $registration->registrationType);

        // A type that auto-confirms at submission (`approval: none`,
        // `confirmation_gate: on_submit` — `SubmitRegistration`'s own
        // inline branch) fires `RegistrationConfirmed` in the very same
        // request, and `MailOnRegistrationConfirmed`'s
        // `registration.confirmed` is already the receipt for it — a
        // second "you're in" mail here would say nothing new.
        if ($nextStep === 'confirmed') {
            return;
        }

        // D-CHK-04: a type that confirms on payment with an instant
        // settlement sends the registrant straight to the checkout. The
        // submission is only a cart line until the money arrives, and
        // payment confirms it — `registration.confirmed` is the one mail
        // such a registration gets. Mailing "you still need to pay" here
        // was the first of several mails to a buyer who may never pay.
        if ($nextStep === 'pay') {
            return;
        }

        $this->mailer->send($registration, 'registration.submitted', new RegistrationMailData(
            ...$this->mailer->commonFields($registration),
            nextStep: $nextStep,
        ), correlationKey: $correlationKey);
    }
}
