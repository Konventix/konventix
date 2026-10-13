<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions\Imports;

use BackedEnum;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Imports\BatchItemResult;
use Konventix\Platform\Imports\ImportContext;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Actions\Concerns\ConsumesQuotas;
use Konventix\Registration\Actions\ConfirmRegistration;
use Konventix\Registration\Data\Imports\ImportRegistrationData;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Events\RegistrationSubmitted;
use Konventix\Registration\Exceptions\ImportQuotaExhaustedException;
use Konventix\Registration\Exceptions\QuotaExhaustedException;
use Konventix\Registration\Models\Registrant;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * One external ticket as one confirmed registration of the attendee's account
 * (the per-ticket part of the Eventula migration): written directly, because
 * `SubmitRegistration`'s guards refuse history (link types, closed sales
 * windows, legal texts), then `RegistrationSubmitted` is announced and
 * `ConfirmRegistration` issues admissions and seat claims. Free and staff
 * tickets arrive with `paymentStatus: none` and are confirmed all the same.
 *
 * Time and import context are the controller's: `BatchRunner` wraps this
 * item's transaction in `ImportClock::at(at)` and `ImportContext`, so
 * `now()` here is already the ticket's time and every message the listeners
 * would send is recorded as `suppressed_import`. Idempotent on the source's
 * reference; the quota is consumed in the claim, i.e. once per created row.
 *
 * Quota ruling: capacity is honoured. A quota with no room refuses the item
 * as `422 quota_exhausted` (nothing consumed, no row, the reference is not
 * claimed) so the operator raises the quota and reruns, instead of the import
 * silently overbooking a venue. A type whose settlement moves money is
 * refused too: confirming it would put a cart line in the registrant's cart.
 *
 * DryRunSafe: rows only. The after-commit work this triggers (seat-claim
 * event, board ping) is dropped with the rollback, and the mail listeners
 * only record suppressed rows inside the transaction.
 */
final class ImportRegistration implements AuthorizingAction, DryRunSafe
{
    use ConsumesQuotas;

    public const string ENTITY = 'registration.registration';

    /** Owned by Identity's ImportAccount; Registration may not import it (ADR-0004). */
    public const string ACCOUNT_ENTITY = 'identity.account';

    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    public function handle(Brand $brand, string $source, ImportRegistrationData $data, int $index): BatchItemResult
    {
        $refs = app(ExternalReferences::class);
        $brandId = (string) $brand->getKey();

        $userId = $refs->find($source, self::ACCOUNT_ENTITY, $data->account, $brandId)
            ?? throw (new ModelNotFoundException)->setModel(Registrant::class, [$data->account]);
        $typeId = $refs->find($source, ImportRegistrationType::ENTITY, $data->registrationType, $brandId)
            ?? throw (new ModelNotFoundException)->setModel(RegistrationType::class, [$data->registrationType]);
        $type = RegistrationType::query()->findOrFail($typeId);

        if ($type->settlement->requestsSettlement()) {
            throw ValidationException::withMessages(['registrationType' => 'An imported ticket needs a type that settles externally or is free.']);
        }

        $claim = $refs->claim($source, self::ENTITY, $data->reference, $brandId, fn (): string => $this->create($type, $userId, $data));

        return $claim->created
            ? BatchItemResult::created($index, $claim->id, $data->reference)
            : BatchItemResult::existing($index, $claim->id, $data->reference);
    }

    private function create(RegistrationType $type, string $userId, ImportRegistrationData $data): string
    {
        try {
            $this->consumeQuotas($type, 1);
        } catch (QuotaExhaustedException $e) {
            throw new ImportQuotaExhaustedException($e->getMessage());
        }

        $registration = Registration::create([
            'registration_type_id' => $type->id,
            'event_id' => $type->event_id,
            'registrant_user_id' => $userId,
            'status' => RegistrationStatus::Submitted,
            'quantity' => 1,
            'payment_status' => $data->paymentStatus === 'paid' ? PaymentStatus::Paid : PaymentStatus::None,
            'organization_name' => null,
            'billing_recipient_name' => null,
            'billing_email' => null,
            'submitted_at' => now(),
        ]);
        $registration->setRelation('registrationType', $type);

        event(new RegistrationSubmitted(
            registrationId: $registration->id,
            registrationTypeId: $type->id,
            eventId: $type->event_id,
            brandId: $registration->brand_id,
            registrantUserId: $registration->registrant_user_id,
            settlement: $type->settlement->value,
            confirmationGate: $type->confirmation_gate->value,
            submittedAt: $registration->submitted_at->toIso8601String(),
            imported: app(ImportContext::class)->active(),
        ));

        return (string) app(ConfirmRegistration::class)->handle($registration)->id;
    }
}
