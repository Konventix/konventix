<?php

declare(strict_types=1);

namespace Konventix\Registration\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use Konventix\Platform\Pricing\PaymentMethodKeys;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\PriceDeclarationData;
use Konventix\Registration\Database\Factories\RegistrationTypeFactory;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PublicOfferStatus;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationVisibility;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Support\EloquentCasts\DataCollectionEloquentCast;

/**
 * The offer, described by explicit axes instead of implicit assumptions
 * (ADR-0005, SPEC.md "Owns" — `RegistrationType`): `visibility`, `approval`,
 * `settlement`, `confirmation_gate`, and `grants` — how many admissions of
 * which role a confirmed registration of this type is entitled to.
 *
 * `event_id` is a plain ULID with no FK: Event is a different module
 * (ADR-0014). `grants` is a JSON column cast to a typed
 * `Spatie\LaravelData\DataCollection<GrantData>` — never a free-form array
 * (ADR-0009).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string $name
 * @property RegistrationVisibility $visibility
 * @property RegistrationApproval $approval
 * @property RegistrationSettlement $settlement
 * @property ConfirmationGate $confirmation_gate
 * @property DataCollection<int, GrantData> $grants
 * @property PriceDeclarationData|null $price_declaration
 * @property int $terms_days
 * @property int|null $max_quantity_per_registration
 * @property string|null $alternative_registration_type_id
 * @property Carbon|null $sales_start
 * @property Carbon|null $sales_end
 * @property list<string> $payment_methods
 * @property string|null $default_payment_method
 * @property string|null $crew_seat_resource_type_id set on the system-managed crew seat type of that category (#803), null for every other type
 * @property Carbon|null $door_starts_at from this instant on a fresh booking is in the door phase (#823), null for no door phase
 * @property numeric-string|null $door_fee_net what the door phase adds to the unit price, net, null for none
 * @property list<string> $door_payment_methods the methods of the door phase; empty keeps the type's own list
 * @property bool $is_addon an extra such as "+1 Tisch" (#821): no ticket, booked only with an own registration of the event
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class RegistrationType extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<RegistrationTypeFactory> */
    use HasFactory, HasUlids;

    /**
     * `grants` defaults to an empty collection rather than a nullable one:
     * `DataCollectionEloquentCast` returns null for a null column, and a
     * type with no grants at all (a pure booth-only exhibitor row, say) is a
     * legitimate empty list, not an absent one.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'grants' => '[]',
        'terms_days' => 14,
        // Explicitly null rather than absent, for the reason above:
        // `maxQuantityPerRegistration()` reads it on instances that were
        // created without ever naming it, and `shouldBeStrict()` refuses a
        // missing attribute.
        'max_quantity_per_registration' => null,
        // Same reason: `alternativeType()` and the form read it on instances
        // that were created without ever naming it.
        'alternative_registration_type_id' => null,
        // ADR-0091: no list of its own (every account the brand offers) and
        // no default of its own, readable on an instance that never named
        // them.
        'payment_methods' => '[]',
        'default_payment_method' => null,
        // #803: readable on an instance that never named it.
        'crew_seat_resource_type_id' => null,
        // #821: readable on an instance that never named it.
        'is_addon' => false,
        // #823: no door phase, readable on an instance that never named it.
        'door_starts_at' => null,
        'door_fee_net' => null,
        'door_payment_methods' => '[]',
    ];

    protected $fillable = [
        'event_id',
        'name',
        'visibility',
        'approval',
        'settlement',
        'confirmation_gate',
        'grants',
        'price_declaration',
        'terms_days',
        'max_quantity_per_registration',
        'alternative_registration_type_id',
        'sales_start',
        'sales_end',
        'payment_methods',
        'default_payment_method',
        'is_addon',
        'door_starts_at',
        'door_fee_net',
        'door_payment_methods',
    ];

    /**
     * How many units of this offer one registration may buy (bugfix round
     * 2026-09-21, Task 19).
     *
     * The column is nullable and **null means one**: a type opts into a
     * larger quantity rather than opting out of it, so every type that
     * predates the column keeps the one-unit behaviour it always had. Every
     * reader goes through here rather than through the raw column, so the
     * null-is-one rule is stated once.
     */
    public function maxQuantityPerRegistration(): int
    {
        return max(1, $this->max_quantity_per_registration ?? 1);
    }

    /**
     * The payment methods this type allows (ADR-0091 point 1, D-REG-32), in
     * `PaymentMethodKeys::ALL` order. Empty means every account the brand
     * offers, and not invoice.
     *
     * The column is the answer, with one repair
     * (`RegistrationSettlement::paymentMethodsOf()`): an `invoice` type whose
     * list is empty — a row written past `CreateRegistrationType`, a factory
     * row — allows invoice only, because that is what its stored settlement
     * means (ADR-0091 point 2). The migration gave every existing invoice
     * type its `["invoice"]`, so on real data the repair never fires; it
     * keeps the editor from showing such a type as "every method" and saving
     * it into an `instant` one.
     *
     * A type nobody pays through the platform (`free`, `external`) allows
     * nothing.
     *
     * @return list<string>
     */
    public function allowedPaymentMethods(): array
    {
        return $this->settlement->paymentMethodsOf($this->payment_methods);
    }

    /**
     * Whether a fresh booking at `$at` is in the type's door phase (#823):
     * the start is set and reached (inclusive, like `sales_start`). A type
     * without a start has no door phase.
     *
     * An instant, so the comparison needs no timezone (see the migration).
     * The phase ends with nothing of its own: it runs to the end of the sales
     * window, after which the type is not on sale at all.
     */
    public function inDoorPhase(?CarbonInterface $at = null): bool
    {
        $at ??= now();

        return $this->door_starts_at !== null && ! $at->lessThan($this->door_starts_at);
    }

    /**
     * What the door phase adds per unit, net, or null when the type has no
     * fee — unset or zero: a phase that only switches the payment methods
     * looks the same to every reader as one with no fee.
     *
     * @return numeric-string|null
     */
    public function doorFeeNet(): ?string
    {
        $fee = $this->door_fee_net;

        return $fee === null || bccomp($fee, '0', 2) <= 0 ? null : $fee;
    }

    /**
     * The unit net a fresh booking at `$at` pays, given the type's base unit
     * net: the base in the normal phase, base plus fee in the door phase.
     *
     * @param  numeric-string  $baseUnitNet
     * @return numeric-string
     */
    public function unitAmountNetAt(string $baseUnitNet, ?CarbonInterface $at = null): string
    {
        $fee = $this->doorFeeNet();

        if ($fee === null || ! $this->inDoorPhase($at)) {
            return $baseUnitNet;
        }

        return bcadd($baseUnitNet, $fee, 2);
    }

    /**
     * The payment methods a fresh booking at `$at` is offered: the type's own
     * list (`allowedPaymentMethods()`) before the door phase, and in it the
     * door list when that is not empty (#823; an empty door list leaves the
     * type's own). A type nobody pays through the platform allows nothing
     * either way.
     *
     * `allowedPaymentMethods()` itself stays the type's own list: the editor
     * reads it to show and save the type, and must not see the phase.
     *
     * @return list<string>
     */
    public function paymentMethodsAt(?CarbonInterface $at = null): array
    {
        if ($this->inDoorPhase($at) && $this->settlement->requestsSettlement()) {
            $door = PaymentMethodKeys::ordered($this->door_payment_methods);

            if ($door !== []) {
                return $door;
            }
        }

        return $this->allowedPaymentMethods();
    }

    /**
     * The pre-selected method at `$at`. In the door phase with a door list, a
     * default the list does not hold falls back to null — the brand's
     * default — rather than pre-selecting a method the buyer cannot use.
     */
    public function defaultPaymentMethodAt(?CarbonInterface $at = null): ?string
    {
        $default = $this->default_payment_method;

        if ($default === null || ! $this->inDoorPhase($at) || ! $this->settlement->requestsSettlement()) {
            return $default;
        }

        $door = PaymentMethodKeys::ordered($this->door_payment_methods);

        return $door === [] || in_array($default, $door, true) ? $default : null;
    }

    /**
     * The type's row grant, if it sells row tickets (#611, ADR-0090): the
     * seating grant with a row size range. A type carries at most one
     * seating grant (`GuardsSeatingGrants`).
     */
    public function rowGrant(): ?GrantData
    {
        foreach ($this->grants as $grant) {
            if ($grant->isRowGrant()) {
                return $grant;
            }
        }

        return null;
    }

    /**
     * The system-managed type of the crew list's seats (#803): free, invite
     * only, one seating grant for one category, kept by `GrantCrewSeat`.
     * The console's lists and the sales figures treat it as what it is.
     */
    public function isCrewSeatType(): bool
    {
        return $this->crew_seat_resource_type_id !== null;
    }

    /**
     * An add-on (#821): an extra such as "+1 Tisch" that grants no ticket and
     * is booked only by somebody with an own registration of the same event
     * (`SubmitRegistration::guardBaseRegistration()`). The shop lists it below
     * the tickets, "my registrations" as an extra.
     */
    public function isAddOn(): bool
    {
        return $this->is_addon;
    }

    /** A row ticket type: one whole row per registration (ADR-0090, D-REG-27). */
    public function isRowTicket(): bool
    {
        return $this->rowGrant() !== null;
    }

    /**
     * Whether a unit of this type takes a place at the event at all
     * (D-REG-33): its grants hold an admission or a seating grant. A type
     * that grants neither — nothing, or only resource claims — occupies
     * nothing, and the capacity figures (`Stats\PublicTicketStats`) leave it
     * out.
     */
    public function occupiesCapacity(): bool
    {
        // The crew's seats are nobody's purchase (#803): they draw on no quota
        // and must not turn the event's public ceiling into "none".
        if ($this->isCrewSeatType()) {
            return false;
        }

        foreach ($this->grants as $grant) {
            if ($grant->kind === GrantKind::Admission || $grant->kind === GrantKind::Seating) {
                return true;
            }
        }

        return false;
    }

    /**
     * The admissions one unit of this type grants — the people of a row
     * ticket ("1 row · 6 people · 10 seats", D-REG-28), and the floor of its
     * row size.
     */
    public function admissionsPerUnit(): int
    {
        $admissions = 0;

        foreach ($this->grants as $grant) {
            if ($grant->kind === GrantKind::Admission) {
                $admissions += $grant->quantity;
            }
        }

        return $admissions;
    }

    /**
     * Whether this type may be bought at `$now` (#218, #216 draft i).
     *
     * Both bounds are nullable and null means "no bound", so a type that
     * declares neither is always on sale — which is how every type behaved
     * before the window existed. The start is inclusive and the end is
     * exclusive: a window advertised as "18:00 to 18:00" opens on the tick
     * and closes on the tick, with no second of overlap between two
     * consecutive windows.
     *
     * The bounds are instants, so this comparison needs no timezone: see the
     * migration's docblock for why a sales window is not an ADR-0027
     * wall-clock time.
     */
    public function isOnSale(?CarbonInterface $now = null): bool
    {
        $now ??= now();

        if ($this->sales_start !== null && $now->lessThan($this->sales_start)) {
            return false;
        }

        return $this->sales_end === null || $now->lessThan($this->sales_end);
    }

    /**
     * Why this type is or is not on the public event page (#405). The third
     * form of the rule beside `isOnSale()` and `scopeSaleNotOver()`: exactly
     * `Offered` and `NotYetOnSale` are what `PublicOffers::query()` lists, and
     * a test over all five outcomes pins the agreement.
     */
    public function publicOfferStatus(?CarbonInterface $now = null): PublicOfferStatus
    {
        $now ??= now();

        return match (true) {
            $this->visibility === RegistrationVisibility::Link => PublicOfferStatus::LinkOnly,
            $this->visibility === RegistrationVisibility::InviteOnly => PublicOfferStatus::InviteOnly,
            $this->sales_end !== null && ! $now->lessThan($this->sales_end) => PublicOfferStatus::SaleEnded,
            $this->sales_start !== null && $now->lessThan($this->sales_start) => PublicOfferStatus::NotYetOnSale,
            default => PublicOfferStatus::Offered,
        };
    }

    /**
     * The SQL half of the same window rule, kept beside `isOnSale()` so the
     * two cannot drift (fix round 1, review finding 4): this module has one
     * window predicate, in two forms, and the landing slot uses this one
     * because it filters in the database.
     *
     * Only the end is filtered. A sale that is over disappears from the
     * landing page; a sale still ahead stays, announced rather than linked,
     * and `isOnSale()` on the row is what tells the two apart (#218).
     *
     * @param  Builder<RegistrationType>  $query
     * @return Builder<RegistrationType>
     */
    public function scopeSaleNotOver(Builder $query): Builder
    {
        return $query->where(fn (Builder $inner) => $inner->whereNull('sales_end')->orWhere('sales_end', '>', now()));
    }

    /**
     * The quotas this type draws on, **in primary-key order** (#233).
     *
     * The order is declared here rather than at each call site because the
     * callers are lock takers: `ConsumesQuotas`, `ReleasesQuotas`,
     * `SubmitRegistration::guardQuantity()`, `ReduceRegistrationQuantity`,
     * `PromoteFromWaitlist` and `ExpireWaitlistOffers` all run
     * `->quotas()->lockForUpdate()->get()`. Unordered, Postgres hands the
     * rows back in pivot-scan order, which differs per type — so two
     * concurrent submissions on two types that share the same two quotas
     * locked them in opposite orders and deadlocked. One `orderBy` on the
     * relation is one place to get it right; six at the call sites is six
     * places to forget it, and the next one would not be reviewed against
     * this bug at all.
     *
     * Ascending `quotas.id` (a ULID) is a total order over every quota in
     * the database, so it holds across types and not merely within one.
     *
     * @return BelongsToMany<Quota, $this>
     */
    public function quotas(): BelongsToMany
    {
        return $this->belongsToMany(Quota::class, 'registration_type_quota')->orderBy('quotas.id');
    }

    /**
     * @return HasMany<Registration, $this>
     */
    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    /**
     * The conditions this type demands a declaration of, in the order the
     * public form renders them (ADR-0066, D-REG-18).
     *
     * Deliberately **not** a frozen axis (D-REG-19): the set stays editable
     * after the type has sold, because the evidence is the snapshot on each
     * `EntryConditionAssertion` and not this pivot. Archived conditions stay
     * attached to the registrations that asserted them, so the relation does
     * not filter them out — a caller building the *editor*'s picker asks for
     * `active()` itself.
     *
     * @return BelongsToMany<EntryCondition, $this>
     */
    public function entryConditions(): BelongsToMany
    {
        return $this->belongsToMany(EntryCondition::class, 'registration_type_entry_condition')
            ->withPivot('position')
            ->withTimestamps()
            ->orderByPivot('position');
    }

    /**
     * The type to offer instead when somebody will not tick the box
     * (D-REG-21) — "Buy the regular ticket instead", and nothing else. It is
     * not an ADR-0005 axis, it grants nothing, and it may be set and cleared
     * at any time.
     *
     * Same module, so a real FK backs it (ADR-0014).
     *
     * @return BelongsTo<RegistrationType, $this>
     */
    public function alternativeType(): BelongsTo
    {
        return $this->belongsTo(self::class, 'alternative_registration_type_id');
    }

    /**
     * This module's read model of the event the type is offered at
     * (ADR-0004) — the waitlist landing reads its slug. Keyed `event_id` on
     * both sides, narrowed by the ordinary brand scope.
     *
     * @return BelongsTo<EventSummary, $this>
     */
    public function eventSummary(): BelongsTo
    {
        return $this->belongsTo(EventSummary::class, 'event_id', 'event_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'visibility' => RegistrationVisibility::class,
            'approval' => RegistrationApproval::class,
            'settlement' => RegistrationSettlement::class,
            'confirmation_gate' => ConfirmationGate::class,
            'grants' => DataCollectionEloquentCast::class.':'.GrantData::class,
            // Nullable single value object (ADR-0017): null means "no price
            // at all" (settlement: free), never a zero price.
            'price_declaration' => PriceDeclarationData::class,
            'terms_days' => 'integer',
            'max_quantity_per_registration' => 'integer',
            'sales_start' => 'datetime',
            'sales_end' => 'datetime',
            // ADR-0091: keys of `Platform\Pricing\PaymentMethodKeys`, read
            // through `allowedPaymentMethods()`.
            'payment_methods' => 'array',
            'is_addon' => 'boolean',
            // #823: an instant like the sales window; the fee is a decimal
            // string, never a float.
            'door_starts_at' => 'datetime',
            'door_fee_net' => 'decimal:2',
            'door_payment_methods' => 'array',
        ];
    }

    protected static function newFactory(): RegistrationTypeFactory
    {
        return RegistrationTypeFactory::new();
    }
}
