<?php

declare(strict_types=1);

namespace Konventix\Registration\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;
use Konventix\Registration\Database\Factories\RegistrationFactory;
use Konventix\Registration\Enums\CartHoldEnded;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationStatus;

/**
 * The contractual act itself (ADR-0005, SPEC.md "Owns" — `Registration`):
 * carries the invoice recipient (which may be an organization rather than
 * the submitting user), the registration status, and — independently — the
 * payment status. Neither status implies the other (SPEC.md "Two
 * independent status fields").
 *
 * `event_id` and `registrant_user_id` are plain ULIDs with no FK: Event and
 * Identity are different modules (ADR-0014). `registrant_user_id` is
 * required, never nullable — D-REG-08 (`docs/inventory/decision-log.md`
 * Round 5): registrants must hold an account in Phase 1, guest registration
 * is deferred.
 *
 * `quantity` is how many units of the offer this act buys (bugfix round
 * 2026-09-21, Task 19): a buyer-chosen fact set at submission and never
 * edited afterwards. It multiplies the quota units the registration holds,
 * the settlement line's quantity and every grant's own multiplicity —
 * `RegistrationType::max_quantity_per_registration` is the ceiling, and its
 * null default of one is why every older row reads as one.
 *
 * `quota_units` is what the registration holds on every quota of its type
 * when that is not its `quantity` (#611, ADR-0090, D-REG-28): a row ticket
 * admits six with quantity one and holds its row's ten seats. Null means
 * `quantity`; `quotaUnits()` is the one reader, and every consume and
 * release path goes through it.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $registration_type_id
 * @property string $event_id
 * @property string $registrant_user_id
 * @property RegistrationStatus $status
 * @property PaymentStatus $payment_status
 * @property int $quantity
 * @property int|null $quota_units null means `quantity` — read through `quotaUnits()`
 * @property string|null $organization_name
 * @property string|null $billing_recipient_name
 * @property string|null $billing_email
 * @property string|null $billing_address_line
 * @property string|null $billing_postal_code
 * @property string|null $billing_city
 * @property string|null $billing_country_code
 * @property string|null $billing_vat_id
 * @property Carbon $submitted_at
 * @property Carbon|null $approved_at
 * @property string|null $approved_by_user_id
 * @property Carbon|null $rejected_at
 * @property string|null $rejected_by_user_id
 * @property string|null $reason_code
 * @property Carbon|null $invoiced_at
 * @property Carbon|null $cart_hold_expires_at read by the confirmation mail only (ADR-0081)
 * @property Carbon|null $payable_lapsed_at set by RecordPayableLapsed, cleared by a new cart line
 * @property string|null $settlement_deferred_via
 * @property Carbon|null $settlement_deferred_due_on the bank transfer's due day, as Commerce announced it (#614)
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $cancelled_at
 * @property string|null $cancelled_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Registration extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<RegistrationFactory> */
    use HasFactory, HasUlids;

    /**
     * A default attribute, not just a column default: `shouldBeStrict()`
     * forbids reading an attribute a freshly created instance never
     * received, and every reader of a registration's quantity — the quota
     * release, the settlement line, the confirmed grants — would otherwise
     * depend on whether the row happened to be re-read after the insert.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'quantity' => 1,
        'quota_units' => null,
    ];

    protected $fillable = [
        'registration_type_id',
        'event_id',
        'registrant_user_id',
        'status',
        'payment_status',
        'quantity',
        'organization_name',
        'billing_recipient_name',
        'billing_email',
        'billing_address_line',
        'billing_postal_code',
        'billing_city',
        'billing_country_code',
        'billing_vat_id',
        'submitted_at',
        'approved_at',
        'approved_by_user_id',
        'rejected_at',
        'rejected_by_user_id',
        'reason_code',
        'confirmed_at',
        'cancelled_at',
        'cancelled_by_user_id',
    ];

    /**
     * The quota units this registration holds on every quota of its type
     * (#611, ADR-0090): its row's seat count for a row ticket, otherwise its
     * `quantity`. Amendments hold their own units on top
     * (`Actions\Concerns\ReleasesQuotas`); a row ticket has none.
     */
    public function quotaUnits(): int
    {
        return $this->quota_units ?? $this->quantity;
    }

    /**
     * An abandoned checkout (D-CHK-05): a registration a cart hold ended
     * (`cart_expired` / `cart_line_removed`) before anybody paid, confirmed
     * or invoiced it. It was never a purchase, so lists hide it by default
     * and the figures do not count it as cancelled; it is also the only
     * thing `registration:purge-abandoned` may delete (D-CHK-06).
     *
     * Everything is read off Registration's own fields — it cannot see
     * admissions or orders (ADR-0004). `confirmed_at`, `invoiced_at` and
     * `payment_status` together say "no money, no ticket, no invoice, ever":
     * a registration that was once confirmed keeps `confirmed_at` after a
     * later cancellation, so it can never match.
     *
     * @param  Builder<Registration>  $query
     */
    public function scopeAbandonedCheckout(Builder $query): void
    {
        $query->where('registrations.status', RegistrationStatus::Cancelled)
            ->whereIn('registrations.reason_code', self::cartHoldReasonCodes())
            ->whereNull('registrations.confirmed_at')
            ->whereNull('registrations.invoiced_at')
            ->whereNotIn('registrations.payment_status', [PaymentStatus::Paid, PaymentStatus::Overdue]);
    }

    /**
     * A registration somebody is still sitting on without having paid
     * (#693 review S3): not cancelled or rejected, money still owed, and
     * nothing that says the buyer's part is done or the hold is over.
     *
     * Excluded on purpose, so that a person who abandons a checkout and tries
     * again never meets the per-person cap: a cart hold whose time has run
     * out but whose cancelling sweep has not come yet (`cart_hold_expires_at`
     * in the past), a lapsed payable, and a payment already on its way by
     * transfer (`settlement_deferred_via`). Paid and free registrations carry
     * no `Pending` status to begin with.
     *
     * @param  Builder<Registration>  $query
     */
    public function scopeOpenUnpaid(Builder $query): void
    {
        $query->whereIn('registrations.status', [
            RegistrationStatus::Submitted,
            RegistrationStatus::Approved,
            RegistrationStatus::Confirmed,
        ])
            ->where('registrations.payment_status', PaymentStatus::Pending)
            ->whereNull('registrations.payable_lapsed_at')
            ->whereNull('registrations.settlement_deferred_via')
            ->where(function (Builder $hold): void {
                $hold->whereNull('registrations.cart_hold_expires_at')
                    ->orWhere('registrations.cart_hold_expires_at', '>', now());
            });
    }

    /**
     * @return list<string>
     */
    private static function cartHoldReasonCodes(): array
    {
        return array_map(fn (CartHoldEnded $case): string => $case->value, CartHoldEnded::cases());
    }

    /**
     * The complement of {@see self::scopeAbandonedCheckout()}: what the
     * lists and figures show by default (D-CHK-05).
     *
     * @param  Builder<Registration>  $query
     */
    public function scopeWithoutAbandonedCheckout(Builder $query): void
    {
        // Written out rather than `whereNot(abandonedCheckout)`: `reason_code`
        // is nullable, and `NOT (NULL IN (...))` is NULL, which would hide
        // every ordinary registration from the list.
        $query->where(function (Builder $inner): void {
            $inner->where('registrations.status', '!=', RegistrationStatus::Cancelled)
                ->orWhereNull('registrations.reason_code')
                ->orWhereNotIn('registrations.reason_code', self::cartHoldReasonCodes())
                ->orWhereNotNull('registrations.confirmed_at')
                ->orWhereNotNull('registrations.invoiced_at')
                ->orWhereIn('registrations.payment_status', [PaymentStatus::Paid, PaymentStatus::Overdue]);
        });
    }

    /**
     * Within-module foreign key — RegistrationType is owned by this same
     * module, so an actual FK constraint is fine (ADR-0014).
     *
     * @return BelongsTo<RegistrationType, $this>
     */
    public function registrationType(): BelongsTo
    {
        return $this->belongsTo(RegistrationType::class);
    }

    /**
     * This module's read model of the event the registration is for
     * (ADR-0004): its name and slug for the registrant's own pages. Keyed
     * `event_id` on both sides — a summary is addressed by the event's
     * ULID, not by its own — and narrowed by the ordinary brand scope.
     *
     * @return BelongsTo<EventSummary, $this>
     */
    public function eventSummary(): BelongsTo
    {
        return $this->belongsTo(EventSummary::class, 'event_id', 'event_id');
    }

    /**
     * The declarations made when this act was submitted (ADR-0066, spec
     * §4.3): one row per condition the type demanded at that moment, with the
     * wording that was shown.
     *
     * There is deliberately no row for a condition added to the type
     * afterwards — the console derives *not asserted* from the absence
     * (D-REG-19) — and a row survives the removal of a condition from the
     * type, because it is evidence rather than configuration.
     *
     * @return HasMany<EntryConditionAssertion, $this>
     */
    public function entryConditionAssertions(): HasMany
    {
        return $this->hasMany(EntryConditionAssertion::class, 'registration_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RegistrationStatus::class,
            'payment_status' => PaymentStatus::class,
            'quantity' => 'integer',
            'quota_units' => 'integer',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'invoiced_at' => 'datetime',
            'cart_hold_expires_at' => 'datetime',
            'settlement_deferred_due_on' => 'date',
            'payable_lapsed_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function newFactory(): RegistrationFactory
    {
        return RegistrationFactory::new();
    }
}
