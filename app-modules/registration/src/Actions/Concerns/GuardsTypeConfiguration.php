<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions\Concerns;

use Illuminate\Validation\ValidationException;
use Konventix\Platform\Pricing\PaymentMethodKeys;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * The combinations of axes a `RegistrationType` may hold (ADR-0005,
 * ADR-0017). Two of them are configuration mistakes that only surface much
 * later, at the worst moment, so they are refused at the source:
 *
 * - A priced settlement with no price declaration. `RequestSettlement` throws
 *   on it — at submission, in front of a registrant, for a type an organizer
 *   saved weeks earlier.
 * - `confirmation_gate: on_payment` on a settlement that never requests
 *   payment. Nothing would ever confirm such a registration: it would sit in
 *   `submitted` forever with no way for anyone to notice why.
 *
 * The third guard is about time rather than logic. Once registrations exist
 * against a type, its terms are what people agreed to; the axes freeze and
 * only the label, its visibility and its quota links stay editable. Changing
 * a settlement or a gate under live registrations does not migrate them — it
 * silently reinterprets them, because the Actions read the type's *current*
 * values when a payment lands or an approval is given.
 *
 * The fourth guard, `GuardsSeatingGrants`, covers the seating grant's own
 * cross-field rules (seating design §7.1) and a row grant's (#611,
 * ADR-0090). A row grant is frozen with the other grants once the type has
 * sold.
 *
 * Payment methods (ADR-0091, D-REG-32) are judged as they will be stored:
 * the settlement is the one `RegistrationTypeData::storedSettlement()`
 * derives from the list, and the default must be one the list allows. The
 * list and the default are not frozen — a change reaches the checkouts
 * requested after it, never a line already in a cart — but the settlement
 * they decide still is: once a type has sold, a list cannot turn it from
 * "invoice only" into a cart type or back, because the two settle
 * differently (a direct order with its Rechnung against a cart line).
 */
trait GuardsTypeConfiguration
{
    use GuardsSeatingGrants;

    private function guardConfiguration(RegistrationTypeData $data): void
    {
        $priced = $data->storedSettlement()->requestsSettlement();

        if ($priced && $data->priceDeclaration === null) {
            throw ValidationException::withMessages([
                // No `:settlement` placeholder: the enum value is a wire
                // value, not a word a translation could use (ADR-0068).
                'priceDeclaration' => __('A type that asks for payment needs a price declaration.'),
            ]);
        }

        if ($data->settlement === RegistrationSettlement::Free && $data->priceDeclaration !== null) {
            throw ValidationException::withMessages([
                'priceDeclaration' => __('A free type cannot carry a price.'),
            ]);
        }

        if ($data->confirmationGate === ConfirmationGate::OnPayment && ! $priced) {
            throw ValidationException::withMessages([
                'confirmationGate' => __('Confirming on payment needs a settlement that asks for payment.'),
            ]);
        }

        $this->guardDefaultPaymentMethod($data);
        $this->guardDoorPhase($data, $priced);
        $this->guardSeatingGrants($data->grants);
        $this->guardRowGrant($data->grants, $data);
        $this->guardAddOn($data);
    }

    /**
     * #823: the door phase adds to a price and narrows the payment methods,
     * so it needs a type that is paid for through the platform; its start may
     * not lie behind the end of the sales window (the phase would never be
     * reached); and its methods are accounts, not invoice, which settles as
     * its own order and cannot be the way a cart line is paid.
     */
    private function guardDoorPhase(RegistrationTypeData $data, bool $priced): void
    {
        if ($data->storedDoorFeeNet() !== null && ($data->priceDeclaration === null || ! $priced)) {
            throw ValidationException::withMessages([
                'doorFeeNet' => __('A door fee needs a type that asks for payment and carries a price.'),
            ]);
        }

        if ($data->doorPaymentMethods !== [] && ! $priced) {
            throw ValidationException::withMessages([
                'doorPaymentMethods' => __('Payment methods for the door phase need a type that asks for payment.'),
            ]);
        }

        foreach ($data->doorPaymentMethods as $method) {
            if (! in_array($method, PaymentMethodKeys::ACCOUNTS, true)) {
                throw ValidationException::withMessages([
                    'doorPaymentMethods' => __('The door phase offers payment accounts only, not invoice.'),
                ]);
            }
        }

        if ($data->storedDoorPaymentMethods() !== [] && $data->storedSettlement() === RegistrationSettlement::Invoice) {
            throw ValidationException::withMessages([
                'doorPaymentMethods' => __('A type that is paid by invoice only has no door payment methods.'),
            ]);
        }

        $doorStart = $data->doorStartsAtInstant();
        $salesEnd = $data->salesEndInstant();

        if ($doorStart !== null && $salesEnd !== null && ! $doorStart->lessThan($salesEnd)) {
            throw ValidationException::withMessages([
                'doorStartsAt' => __('The door phase must start before the sales window ends.'),
            ]);
        }
    }

    /**
     * #821: an add-on is an extra to somebody's own ticket, so it grants no
     * ticket itself — a seat or a resource claim, never an admission.
     */
    private function guardAddOn(RegistrationTypeData $data): void
    {
        if (! $data->isAddOn) {
            return;
        }

        foreach ($data->grants as $grant) {
            if ($grant->kind === GrantKind::Admission) {
                throw ValidationException::withMessages([
                    'isAddOn' => __('An add-on grants no ticket of its own: remove the admission grant or make it an ordinary type.'),
                ]);
            }
        }
    }

    /**
     * ADR-0091 point 3: a type's default is one of its own methods. With no
     * list of its own the type allows every account the brand offers and
     * not invoice, so the default is one of the accounts. Whether the brand
     * has connected it is not asked: an unconnected default simply does not
     * match until it is (#617).
     */
    private function guardDefaultPaymentMethod(RegistrationTypeData $data): void
    {
        $default = $data->storedDefaultPaymentMethod();

        if ($default === null) {
            return;
        }

        $methods = $data->storedPaymentMethods();
        $allowed = $methods === [] ? PaymentMethodKeys::ACCOUNTS : $methods;

        if (! in_array($default, $allowed, true)) {
            throw ValidationException::withMessages([
                'defaultPaymentMethod' => $methods === []
                    ? __('Without a list of its own, a type allows every method the brand offers except invoice; the default must be one of those.')
                    : __('The default payment method must be one of the methods this type allows.'),
            ]);
        }
    }

    /**
     * @return list<string> the axes that may no longer change
     */
    private function frozenAxes(RegistrationType $type, RegistrationTypeData $data): array
    {
        $hasRegistrations = Registration::withoutBrandScope()
            ->where('registration_type_id', $type->getKey())
            ->exists();

        if (! $hasRegistrations) {
            return [];
        }

        $changed = [];

        $comparisons = [
            'eventId' => [$type->event_id, $data->eventId],
            'approval' => [$type->approval, $data->approval],
            'settlement' => [$type->settlement, $data->storedSettlement()],
            'confirmationGate' => [$type->confirmation_gate, $data->confirmationGate],
            'termsDays' => [$type->terms_days, $data->termsDays],
            'grants' => [
                json_encode($type->grants->toArray()),
                json_encode(array_map(fn (GrantData $grant): array => $grant->toArray(), $data->grants)),
            ],
            'priceDeclaration' => [
                $type->price_declaration?->toJson(),
                $data->priceDeclaration?->toJson(),
            ],
        ];

        foreach ($comparisons as $field => [$current, $next]) {
            if ($current !== $next) {
                $changed[] = $field;
            }
        }

        // ADR-0091 point 2: paid both before and after, so what moved the
        // derived settlement is the list — the field to point at.
        if (in_array('settlement', $changed, true)
            && $type->settlement->requestsSettlement()
            && $data->storedSettlement()->requestsSettlement()) {
            $changed = array_map(
                static fn (string $field): string => $field === 'settlement' ? 'paymentMethods' : $field,
                $changed,
            );
        }

        return $changed;
    }

    private function guardFrozenAxes(RegistrationType $type, RegistrationTypeData $data): void
    {
        $changed = $this->frozenAxes($type, $data);

        if ($changed === []) {
            return;
        }

        $messages = array_fill_keys(
            $changed,
            __('This type already has registrations; its terms are frozen. Create a new type instead.'),
        );

        if (array_key_exists('paymentMethods', $messages)) {
            $messages['paymentMethods'] = __('This type already has registrations: invoice as the only method and a list with other methods settle differently, so switching between them needs a new type.');
        }

        throw ValidationException::withMessages($messages);
    }
}
