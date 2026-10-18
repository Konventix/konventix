<?php

declare(strict_types=1);

namespace Konventix\Registration\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Data\AttachmentData;
use Konventix\Messaging\Sending\MessageAlreadyLogged;
use Konventix\Platform\Imports\ImportContext;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Registration\Data\RegistrationMailData;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Mail\RegistrationMailer;
use Konventix\Registration\Models\Registration;
use Spatie\LaravelData\DataCollection;
use Throwable;

/**
 * ADR-0048 point 3: Registration owns `RegistrationConfirmed` — the one
 * event that materializes entitlements — so Registration tells the
 * registrant their entry is settled and points them at their own
 * registration page for what comes next (`registration.confirmed`).
 *
 * `RegistrationConfirmed`'s payload carries `grants`, but this listener
 * re-reads the registration the same way the other four do: the mail names
 * the type, not a line-by-line grant breakdown that duplicates the "my
 * registrations" page.
 *
 * The re-read is also what makes `cartFields()` work (#210): with the shop
 * on, Commerce has just taken this registration's `instant` settlement into
 * the registrant's cart and `RecordCartHoldOnLinePlaced` has stamped the
 * hold's deadline on the row — `ConfirmRegistration` requests the
 * settlement before it announces the confirmation for exactly this reason.
 * On every other path both fields are null and the mail reads as before.
 *
 * Queued, after commit (0.24.2 A4b): the cart-hold stamp written by
 * `RecordCartHoldOnLinePlaced` in the same transaction is committed when the
 * worker runs, so `cartFields()` reads the final value. `$imported`
 * re-enters `ImportContext` so imported history stays `suppressed_import`.
 */
final class MailOnRegistrationConfirmed implements ShouldQueue
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(private readonly RegistrationMailer $mailer) {}

    public function handle(RegistrationConfirmed $event): void
    {
        if ($event->imported) {
            app(ImportContext::class)->run(fn () => $this->deliver($event));

            return;
        }

        $this->deliver($event);
    }

    public function failed(RegistrationConfirmed $event, Throwable $exception): void
    {
        Log::error('registration.confirmed mail lost after its retries.', [
            'registration_id' => $event->registrationId,
            'brand_id' => $event->brandId,
            'reason' => $exception->getMessage(),
        ]);
    }

    private function deliver(RegistrationConfirmed $event): void
    {
        // A retry after a throw past SendMessage's log row must not send twice.
        $correlationKey = "registration:{$event->registrationId}:confirmed";

        if (app(MessageAlreadyLogged::class)->handle($event->brandId, $correlationKey, 'registration.confirmed')) {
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

        $cart = $this->mailer->cartFields($registration);
        $calendarAttachment = $this->mailer->calendarAttachment($registration);

        $this->mailer->send(
            $registration,
            'registration.confirmed',
            new RegistrationMailData(
                ...$this->mailer->commonFields($registration),
                cartUrl: $cart['cartUrl'],
                cartHoldExpiresAt: $cart['cartHoldExpiresAt'],
            ),
            attachments: $calendarAttachment === null ? null : new DataCollection(AttachmentData::class, [$calendarAttachment]),
            correlationKey: $correlationKey,
        );
    }
}
