<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Imports\ImportContext;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Registration\Actions\Concerns\BuildsGrantPayload;
use Konventix\Registration\Actions\Concerns\LoadsRegistrationType;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Exceptions\IllegalRegistrationStateTransitionException;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Settlement\RequestSettlement;

/**
 * The one Action that materializes entitlements (ADR-0005, SPEC.md "Public
 * contract" — `RegistrationConfirmed`). Called from inside
 * `SubmitRegistration`'s transaction when `confirmation_gate: on_submit`
 * (and `settlement: free`), and from inside `ApproveRegistration`'s when
 * `confirmation_gate: on_approval`. `confirmation_gate: on_payment` is not
 * wired to anything yet — Commerce's `OrderPaid` consumption is a TODO.md
 * Phase 2 backlog item — so this Action is never called on that path in
 * Phase 1.
 *
 * For settlements that move money (`RegistrationSettlement::requestsSettlement()`),
 * this Action emits `RegistrationSettlementRequested` — except on
 * `confirmation_gate: on_payment`, where `SubmitRegistration` already
 * emitted it at submission (confirmation there is *caused by* the payment,
 * so requesting settlement again would loop). A `settlement: free`
 * registration still never causes a Commerce record (ADR-0026).
 *
 * The settlement request goes out *before* `RegistrationConfirmed`, not
 * after. Both sit inside the one transaction and the registration row is
 * already `confirmed` when either fires, so nothing downstream sees a
 * different state — but Commerce answers a settlement request
 * synchronously, and that answer is a cart line plus its hold
 * (ADR-0080). Announcing the confirmation second is
 * what lets `MailOnRegistrationConfirmed` — the only push a registrant on
 * an `on_submit`/`on_approval` gate gets — name the cart the money is
 * actually waiting in (#210). Emitted the other way round, the mail was
 * composed a few microseconds before the line it should have linked to
 * existed.
 *
 * `$withDoorFee` is the fresh submission's alone (#823, see
 * `RequestSettlement`): `SubmitRegistration` passes it for an `on_submit`
 * gate, whose settlement request goes out from here. An approval or an
 * order paid confirms at the type's normal terms.
 *
 * Inner and system-only (ADR-0015 step 2 R7): Submit, Approve, the order-paid
 * path and the import call it with `->handle()`; no person dispatches it.
 */
final class ConfirmRegistration implements AuthorizesRows, AuthorizingAction
{
    use BuildsGrantPayload;
    use LoadsRegistrationType;
    use SystemOnly;

    public function __construct(
        private readonly RequestSettlement $requestSettlement,
    ) {}

    /**
     * @var list<RegistrationStatus>
     */
    private const array LEGAL_FROM_STATES = [
        RegistrationStatus::Submitted,
        RegistrationStatus::Approved,
    ];

    public function handle(Registration $registration, bool $withDoorFee = false): Registration
    {
        return DB::transaction(function () use ($registration, $withDoorFee): Registration {
            $this->guardTransition($registration);

            $registration->forceFill([
                'status' => RegistrationStatus::Confirmed,
                'confirmed_at' => now(),
            ])->save();

            // Explicit load: Model::shouldBeStrict() (non-production)
            // forbids lazy-loading an unloaded relation through the magic
            // property, so a caller that only had the registration's ID
            // (ApproveRegistration, or a future controller) must not trip it.
            // Through the trait, because `RecordOrderPaidForRegistration`
            // reaches this Action from a Commerce listener that may run with
            // no brand in context (#236).
            $registrationType = $this->registrationTypeOf($registration);

            if (
                $registrationType->settlement->requestsSettlement()
                && $registrationType->confirmation_gate !== ConfirmationGate::OnPayment
            ) {
                $this->requestSettlement->handle($registration, $registrationType, withDoorFee: $withDoorFee);
            }

            event(new RegistrationConfirmed(
                registrationId: $registration->id,
                registrationTypeId: $registrationType->id,
                eventId: $registration->event_id,
                brandId: $registration->brand_id,
                registrantUserId: $registration->registrant_user_id,
                confirmedAt: $registration->confirmed_at->toIso8601String(),
                // Task 19: the buyer's quantity multiplies every grant, and
                // it is multiplied exactly here — the payload is the one
                // contract Admission, Resources and Community read, so
                // three double tickets reach them as six admissions and six
                // seats without any of them learning that a registration
                // has a quantity at all.
                grants: $this->grantPayloadOf($registrationType, $registration),
                // ADR-0066 §6.4, D-ADM-06: what the door will have to ask
                // for, beside the grants and not inside them. Scalars only
                // — Admission stamps them and never reads a Registration
                // table (ADR-0004).
                entryConditionKeys: $this->entryConditionKeysOf($registrationType),
                // #329: the attendee list's ticket type label. A scalar, so
                // Admission never reads a RegistrationType (ADR-0004).
                registrationTypeName: $registrationType->name,
                imported: app(ImportContext::class)->active(),
            ));

            return $registration->refresh();
        });
    }

    /**
     * The type's conditions as the door and the ticket need them: the
     * condition's own `key` (the door's idempotency handle and the
     * assertion's match), the `name` it is called by, how it is verified,
     * and the hint that tells the holder what to bring.
     *
     * `assertion_text` is deliberately **not** here. That sentence is the
     * declaration the registrant made and belongs in the assertion row and
     * the subject's own export; a door does not need somebody's wording to
     * look at a student card, and a ticket printing it would put a
     * declaration about a person on a piece of paper they hand to a
     * stranger (spec §11).
     *
     * `withoutGlobalScope(BrandScope::class)` on the relation: this Action
     * is reached from a Commerce listener that may run inside a console
     * request, where the scope hardens a brand-owned relation query to zero
     * rows and the list would silently come back empty
     * (.ai/rules/app-modules-src.md, #236).
     *
     * @return list<array{key: string, label: string, verification: string, document_hint: string|null}>
     */
    private function entryConditionKeysOf(RegistrationType $registrationType): array
    {
        return array_values($registrationType->entryConditions()
            ->withoutGlobalScope(BrandScope::class)
            ->get()
            ->map(fn (EntryCondition $condition): array => [
                'key' => $condition->key,
                'label' => $condition->name,
                'verification' => $condition->verification->value,
                'document_hint' => $condition->document_hint,
            ])
            ->all());
    }

    private function guardTransition(Registration $registration): void
    {
        if (! in_array($registration->status, self::LEGAL_FROM_STATES, true)) {
            throw IllegalRegistrationStateTransitionException::forTransition($registration, RegistrationStatus::Confirmed);
        }
    }
}
