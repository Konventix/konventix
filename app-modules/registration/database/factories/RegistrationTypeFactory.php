<?php

declare(strict_types=1);

namespace Konventix\Registration\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\PriceDeclarationData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PriceDisplay;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Enums\SeatingMode;
use Konventix\Registration\Enums\TaxClass;
use Konventix\Registration\Models\RegistrationType;

/**
 * @extends Factory<RegistrationType>
 */
class RegistrationTypeFactory extends Factory
{
    /** @var class-string<RegistrationType> */
    protected $model = RegistrationType::class;

    /**
     * No `brand_id` here on purpose: BelongsToBrand stamps it from the
     * resolved brand context. `event_id` is a plain ULID (ADR-0014) — Event
     * is a different module, so this deliberately does not create a real
     * `Event` row.
     *
     * Default axes are public / none / free / on_submit — the simplest
     * end-to-end Phase 1 path — with `->inviteOnly()`, `->requiringApproval()`,
     * `->settlement()` and `->confirmationGate()` states to move each axis
     * independently for the other ADR-0005 profiles.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_id' => (string) Str::ulid(),
            'name' => Str::title(fake()->unique()->word().' '.fake()->word()).' Registration',
            'visibility' => RegistrationVisibility::Public,
            'approval' => RegistrationApproval::None,
            'settlement' => RegistrationSettlement::Free,
            'confirmation_gate' => ConfirmationGate::OnSubmit,
            'grants' => [
                new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 1),
            ],
        ];
    }

    /**
     * The ceiling on how many units one registration of this type may buy
     * (Task 19). Left null by default — null means one, so every existing
     * factory call keeps the single-unit behaviour.
     */
    public function maxQuantityPerRegistration(?int $max): static
    {
        return $this->state(fn (array $attributes): array => [
            'max_quantity_per_registration' => $max,
        ]);
    }

    public function forEvent(string $eventId): static
    {
        return $this->state(fn (array $attributes): array => [
            'event_id' => $eventId,
        ]);
    }

    public function visibility(RegistrationVisibility $visibility): static
    {
        return $this->state(fn (array $attributes): array => [
            'visibility' => $visibility,
        ]);
    }

    public function inviteOnly(): static
    {
        return $this->visibility(RegistrationVisibility::InviteOnly);
    }

    public function requiringApproval(): static
    {
        return $this->state(fn (array $attributes): array => [
            'approval' => RegistrationApproval::Required,
        ]);
    }

    /**
     * ADR-0091 point 2: the list the settlement means on its own — an
     * `invoice` type allows invoice only, which is what the migration wrote
     * for every real one, and any other type has no list. Chain
     * `->paymentMethods()` after this one to name a list of its own.
     */
    public function settlement(RegistrationSettlement $settlement): static
    {
        return $this->state(fn (array $attributes): array => [
            'settlement' => $settlement,
            'payment_methods' => $settlement->paymentMethodsOf([]),
        ]);
    }

    public function confirmationGate(ConfirmationGate $gate): static
    {
        return $this->state(fn (array $attributes): array => [
            'confirmation_gate' => $gate,
        ]);
    }

    /**
     * @param  list<GrantData>  $grants
     */
    public function withGrants(array $grants): static
    {
        return $this->state(fn (array $attributes): array => [
            'grants' => $grants,
        ]);
    }

    /**
     * The payment methods the type allows and the one it pre-selects
     * (ADR-0091). Stored as given — the derived settlement is
     * `CreateRegistrationType`'s job, so combine with `->settlement(...)`,
     * chained before this. Left alone, a type allows every account the
     * brand offers, and an `invoice` type invoice only.
     *
     * @param  list<string>  $methods
     */
    public function paymentMethods(array $methods, ?string $default = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'payment_methods' => $methods,
            'default_payment_method' => $default,
        ]);
    }

    /**
     * A row ticket type (#611, ADR-0090): `$admissions` people and one whole
     * row of `$min` to `$max` seats of `$categoryIds` (fresh ULIDs when
     * none are given — Resources' categories, no FK), picked by the
     * holders. Built past the guards like every factory row; the shape is
     * the one `GuardsSeatingGrants::guardRowGrant()` accepts.
     *
     * @param  list<string>|null  $categoryIds
     */
    public function rowTicket(int $admissions = 6, int $min = 6, int $max = 10, ?array $categoryIds = null): static
    {
        return $this->withGrants([
            new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: $admissions),
            new GrantData(
                kind: GrantKind::Seating,
                role: 'row',
                quantity: 1,
                resourceTypeIds: $categoryIds ?? [(string) Str::ulid()],
                seatingMode: SeatingMode::Pick,
                rowSeatsMin: $min,
                rowSeatsMax: $max,
            ),
        ]);
    }

    /**
     * A sales window (#218, #216 draft i). Both bounds are optional and
     * default to null — "no bound" — so `->salesWindow(start: ...)` declares
     * an opening date without inventing a closing one.
     */
    public function salesWindow(?string $start = null, ?string $end = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'sales_start' => $start,
            'sales_end' => $end,
        ]);
    }

    /**
     * The door phase (#823, "Abendkasse"): its start, the fee per unit net
     * and the payment methods of the phase.
     *
     * @param  numeric-string|null  $feeNet
     * @param  list<string>  $methods
     */
    public function doorPhase(?string $startsAt, ?string $feeNet = '10.00', array $methods = []): static
    {
        return $this->state(fn (array $attributes): array => [
            'door_starts_at' => $startsAt,
            'door_fee_net' => $feeNet,
            'door_payment_methods' => $methods,
        ]);
    }

    /**
     * A priced type (ADR-0017). Settlement stays whatever the other states
     * set it to — a price declaration and the settlement axis are
     * independent; combine with `->settlement(...)`.
     *
     * @param  numeric-string  $unitAmountNet
     */
    public function priced(
        string $unitAmountNet = '30.00',
        TaxClass $taxClass = TaxClass::Standard,
        PriceDisplay $display = PriceDisplay::Gross,
    ): static {
        return $this->state(fn (array $attributes): array => [
            'price_declaration' => new PriceDeclarationData(
                unitAmountNet: $unitAmountNet,
                taxClass: $taxClass,
                display: $display,
            ),
        ]);
    }

    /**
     * The ADR-0005 exhibitor profile: public / required / invoice /
     * on_approval, priced, with 30-day payment terms.
     */
    public function invoiceSettled(): static
    {
        return $this
            ->requiringApproval()
            ->settlement(RegistrationSettlement::Invoice)
            ->confirmationGate(ConfirmationGate::OnApproval)
            ->priced(unitAmountNet: '250.00', display: PriceDisplay::Net)
            ->state(['terms_days' => 30]);
    }
}
