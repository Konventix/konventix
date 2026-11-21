<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Carbon\CarbonImmutable;
use Konventix\Platform\Pricing\PaymentMethodKeys;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Models\RegistrationType;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\Date;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The registration-type form: one source of validation rules, Inertia props
 * and generated TypeScript (ADR-0009) for the offer's four axes (ADR-0005),
 * its grants, its price declaration (ADR-0017) and the quotas it draws on.
 *
 * The *combinations* those axes may form are not validated here. A priced
 * settlement without a price, or an `on_payment` gate on a type nobody ever
 * pays for, is a cross-field invariant that must hold however the type was
 * created — so `CreateRegistrationType`/`UpdateRegistrationType` enforce it
 * through `GuardsTypeConfiguration`, and a tinker session gets the same
 * refusal this form does.
 */
#[TypeScript]
final class RegistrationTypeData extends Data
{
    /**
     * @param  list<GrantData>  $grants
     * @param  list<string>  $quotaIds
     * @param  list<string>  $entryConditionIds
     */
    public function __construct(
        #[Required, Ulid]
        public readonly string $eventId,

        #[Required, StringType, Max(255)]
        public readonly string $name,

        #[Required]
        public readonly RegistrationVisibility $visibility,

        #[Required]
        public readonly RegistrationApproval $approval,

        #[Required]
        public readonly RegistrationSettlement $settlement,

        #[Required]
        public readonly ConfirmationGate $confirmationGate,

        #[Required, IntegerType, Min(0), Max(365)]
        public readonly int $termsDays,

        /**
         * The ceiling on how many units one registration of this type may
         * buy (bugfix round 2026-09-21, Task 19). Null means one — a type
         * opts in, and `RegistrationType::maxQuantityPerRegistration()` is
         * the one place that rule is written down.
         */
        #[Nullable, IntegerType, Min(1), Max(100)]
        public readonly ?int $maxQuantityPerRegistration = null,

        /** @var list<GrantData> */
        #[DataCollectionOf(GrantData::class)]
        public readonly array $grants = [],

        #[Nullable]
        public readonly ?PriceDeclarationData $priceDeclaration = null,

        /** @var list<string> */
        #[ArrayType]
        public readonly array $quotaIds = [],

        /**
         * The entry conditions this type demands a declaration of, in the
         * order the public form renders them (ADR-0066, D-REG-18).
         *
         * Deliberately **not** a frozen axis (D-REG-19): the set stays
         * editable after the type has sold. The evidence is the snapshot on
         * each assertion, not this list, so an edit reinterprets nobody —
         * it only changes what the *next* submission is asked to declare.
         */
        /** @var list<string> */
        #[ArrayType]
        public readonly array $entryConditionIds = [],

        /**
         * "Buy the regular ticket instead" and nothing else (D-REG-21): the
         * type offered beside a submission refused at the checkbox. Not an
         * ADR-0005 axis, grants nothing, set and cleared at any time.
         */
        #[Nullable, Ulid]
        public readonly ?string $alternativeRegistrationTypeId = null,

        /**
         * The sales window (#218, #216 draft i). ISO-8601 instants with an
         * offset, in and out — not wall-clock digits (#237, the shape #202
         * settled for a policy version's effective date).
         *
         * A sales window is an instant, not an ADR-0027 event time: the
         * migration's docblock says why. The browser is the only party that
         * knows which clock the operator typed on, so it resolves its
         * `datetime-local` value against its own zone before sending, and
         * `salesStartInstant()` below normalises whatever offset arrives to
         * UTC. Sending the string through unchanged is what made "Last
         * Minute Ticket" open two hours late on dev.
         */
        #[Nullable, Date]
        public readonly ?string $salesStart = null,

        #[Nullable, Date]
        public readonly ?string $salesEnd = null,

        /**
         * The payment methods the type allows (ADR-0091 point 1, D-REG-32):
         * keys of `PaymentMethodKeys::ALL`, the brand's connectable
         * providers plus `invoice`. Empty means every account the brand
         * offers, not invoice. Not a frozen axis, but it decides the stored
         * `settlement` (see `storedSettlement()`), which is one.
         *
         * Absent — a caller that predates the list — is the empty list,
         * except for an `invoice` settlement, which keeps meaning "invoice
         * only" (`storedPaymentMethods()`).
         */
        /** @var list<string> */
        #[ArrayType]
        public readonly array $paymentMethods = [],

        /**
         * The method the checkout pre-selects for this type (ADR-0091
         * point 3), or null to leave it to the brand's default (#617). One
         * of the list; with an empty list one of the accounts, never invoice.
         */
        #[Nullable, StringType]
        public readonly ?string $defaultPaymentMethod = null,

        /**
         * #821: an add-on such as "+1 Tisch" — no ticket of its own, booked
         * only by somebody with an own registration of the same event, listed
         * as an extra. Absent (a caller that predates it) is false.
         */
        #[BooleanType]
        public readonly bool $isAddOn = false,

        /**
         * The door phase (#823, "Abendkasse"): from this instant on a fresh
         * booking pays `doorFeeNet` more per unit and sees only
         * `doorPaymentMethods`. An instant with an offset, in and out, like
         * the sales window (#237) — `doorStartsAtInstant()` normalises it.
         * Not a frozen axis: like the window it reinterprets no existing
         * registration, only the bookings made after it.
         */
        #[Nullable, Date]
        public readonly ?string $doorStartsAt = null,

        /**
         * What the door phase adds to the unit price, net, a decimal string
         * ("10.00"), never a float. Needs a priced type
         * (`GuardsTypeConfiguration`).
         */
        #[Nullable, StringType]
        public readonly ?string $doorFeeNet = null,

        /**
         * The payment methods of the door phase, keys of
         * `PaymentMethodKeys::ACCOUNTS` (invoice settles differently and is
         * refused). Empty keeps the type's own list in the phase.
         */
        /** @var list<string> */
        #[ArrayType]
        public readonly array $doorPaymentMethods = [],
    ) {}

    /**
     * The list to store, in `PaymentMethodKeys::ALL` order (ADR-0091 point
     * 2). A type nobody pays through the platform (`free`, `external`)
     * stores none — the editor hides the picker for them, so whatever it
     * still holds is not a choice. An `invoice` settlement sent without a
     * list is "invoice only", which is what it meant before the list
     * existed: the seeders, the import, the token API and every older form
     * keep creating the invoice type they always created.
     *
     * @return list<string>
     */
    public function storedPaymentMethods(): array
    {
        return $this->settlement->paymentMethodsOf($this->paymentMethods);
    }

    /**
     * The settlement to store, derived from the list for a paid type
     * (ADR-0091 point 2): exactly `[invoice]` is `invoice` — today's invoice
     * type, unchanged in every path — and every other paid list is
     * `instant`, so the line goes to the cart. The editor sends `instant`
     * for "paid" and lets this decide; `free` and `external` pass through.
     */
    public function storedSettlement(): RegistrationSettlement
    {
        if (! $this->settlement->requestsSettlement()) {
            return $this->settlement;
        }

        return $this->storedPaymentMethods() === [PaymentMethodKeys::INVOICE]
            ? RegistrationSettlement::Invoice
            : RegistrationSettlement::Instant;
    }

    /**
     * The default to store: none for a type nobody pays through the
     * platform, otherwise as sent (`GuardsTypeConfiguration` checks it
     * against the list).
     */
    public function storedDefaultPaymentMethod(): ?string
    {
        if (! $this->settlement->requestsSettlement() || $this->defaultPaymentMethod === '') {
            return null;
        }

        return $this->defaultPaymentMethod;
    }

    /**
     * The submitted window bounds as absolute moments in UTC.
     *
     * `registration_types.sales_start`/`sales_end` are zone-less columns and
     * Eloquent formats a Carbon in whatever zone that instance carries, so a
     * value parsed as `+02:00` would be written down as its local digits and
     * read back two hours wrong — #237, and the same normalisation
     * `PolicyVersionData::effectiveAtInstant()` makes for the same reason.
     */
    public function salesStartInstant(): ?CarbonImmutable
    {
        return self::asInstant($this->salesStart);
    }

    public function salesEndInstant(): ?CarbonImmutable
    {
        return self::asInstant($this->salesEnd);
    }

    /** The door phase's start as an absolute moment in UTC (see `salesStartInstant()`). */
    public function doorStartsAtInstant(): ?CarbonImmutable
    {
        return self::asInstant($this->doorStartsAt);
    }

    /**
     * The fee to store: null for none (absent or blank), otherwise a
     * two-decimal string so the column and every reader agree on the shape.
     *
     * @return numeric-string|null
     */
    public function storedDoorFeeNet(): ?string
    {
        if ($this->doorFeeNet === null || trim($this->doorFeeNet) === '' || ! is_numeric($this->doorFeeNet)) {
            return null;
        }

        return number_format((float) $this->doorFeeNet, 2, '.', '');
    }

    /**
     * The door list to store, in `PaymentMethodKeys::ALL` order. A type
     * nobody pays through the platform has none, like `storedPaymentMethods()`.
     *
     * @return list<string>
     */
    public function storedDoorPaymentMethods(): array
    {
        return $this->settlement->requestsSettlement()
            ? PaymentMethodKeys::ordered($this->doorPaymentMethods)
            : [];
    }

    private static function asInstant(?string $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value)->utc();
    }

    /**
     * Every entry here is written out in full, on purpose.
     *
     * laravel-data 4.x **replaces** the inferred ruleset for any key this
     * method returns rather than merging into it
     * (`DataValidationRulesResolver`: `$shouldMergeRules ? merge() : add()`,
     * and this class carries no `#[MergeValidationRules]`). Returning the
     * cross-field rule alone therefore silently dropped `nullable` and
     * `date` from `salesEnd`, and the admin form — which transforms on every
     * submit and so always sends both keys, null when the input is empty —
     * could no longer save *any* type, windowed or not (fix round 1,
     * review finding 1). `EventData::rules()` gets away with the short form
     * only because its `endsAt` is required and always a date.
     *
     * `quotaIds` is here for the same reason: the inferred ruleset makes a
     * non-nullable array `required`, and Laravel's `required` rejects the
     * empty array the form sends when no quota is ticked.
     *
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'salesStart' => ['nullable', 'date'],
            // `after` is cross-field, so it cannot live on the `salesEnd`
            // attribute alone. A window that ends before it starts is never
            // on sale, and nothing downstream would say so.
            'salesEnd' => ['nullable', 'date', 'after:salesStart'],
            // Absent is fine (the quick-create form omits it); present must
            // be an array, empty included.
            'quotaIds' => ['sometimes', 'array'],
            // Same shape, same reason: a type that demands no declaration
            // sends an empty array, which the inferred `required` refuses.
            'entryConditionIds' => ['sometimes', 'array'],
            'entryConditionIds.*' => ['ulid'],
            // ADR-0091: absent is the empty list (every account the brand
            // offers); present, each key once and from the vocabulary.
            'paymentMethods' => ['sometimes', 'array'],
            'paymentMethods.*' => ['string', 'distinct', 'in:'.implode(',', PaymentMethodKeys::ALL)],
            'defaultPaymentMethod' => ['nullable', 'string', 'in:'.implode(',', PaymentMethodKeys::ALL)],
            // #821: absent is an ordinary type.
            'isAddOn' => ['sometimes', 'boolean'],
            // #823: all three absent or null is "no door phase".
            'doorStartsAt' => ['nullable', 'date'],
            'doorFeeNet' => ['nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'doorPaymentMethods' => ['sometimes', 'array'],
            'doorPaymentMethods.*' => ['string', 'distinct', 'in:'.implode(',', PaymentMethodKeys::ALL)],
        ];
    }

    public static function fromModel(RegistrationType $type): self
    {
        return new self(
            eventId: $type->event_id,
            name: $type->name,
            visibility: $type->visibility,
            approval: $type->approval,
            settlement: $type->settlement,
            confirmationGate: $type->confirmation_gate,
            termsDays: $type->terms_days,
            maxQuantityPerRegistration: $type->max_quantity_per_registration,
            grants: array_values($type->grants->all()),
            priceDeclaration: $type->price_declaration,
            quotaIds: array_values($type->quotas->pluck('id')->all()),
            entryConditionIds: array_values($type->entryConditions->pluck('id')->all()),
            alternativeRegistrationTypeId: $type->alternative_registration_type_id,
            salesStart: $type->sales_start?->toIso8601String(),
            salesEnd: $type->sales_end?->toIso8601String(),
            paymentMethods: $type->allowedPaymentMethods(),
            defaultPaymentMethod: $type->default_payment_method,
            isAddOn: $type->is_addon,
            doorStartsAt: $type->door_starts_at?->toIso8601String(),
            doorFeeNet: $type->door_fee_net,
            doorPaymentMethods: PaymentMethodKeys::ordered($type->door_payment_methods),
        );
    }
}
