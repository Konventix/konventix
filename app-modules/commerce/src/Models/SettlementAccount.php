<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\SettlementAccountFactory;
use Konventix\Commerce\Settlement\ProvidesDeferredSettlement;
use Konventix\Commerce\Settlement\ProvidesHostedCheckout;
use Konventix\Commerce\Settlement\SettlementAdapter;
use Konventix\Commerce\Settlement\Stripe\StripeCredentials;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A brand's connected settlement account (ADR-0007): whose PSP account money
 * for this brand's orders flows into. For Mollie and Unzer that is the
 * brand's own key on this row; for Stripe the row is only the flag that
 * says this brand sells through the one Stripe account the instance holds
 * (ADR-0058 point 3), plus the words the payer sees — `checkout_label` on
 * the button and `statement_descriptor_suffix` on their card statement.
 *
 * The platform never holds funds, so this is not a wallet — it is the
 * identity an adapter acts on behalf of. `SettlementAdapter::markOrderPaid()`
 * has taken an `$accountId` since Phase 1 precisely so no adapter could ever
 * be written that acts without one; this is what that id finally refers to.
 *
 * A brand with no row settles through the `manual` provider, which is the
 * honest description of booking a bank transfer by hand — not a degraded
 * state, and the only mode the definition of done actually requires.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $provider
 * @property string|null $label
 * @property string|null $checkout_label
 * @property string|null $statement_descriptor_suffix
 * @property string|null $provider_account_id
 * @property array<string, string>|null $credentials
 * @property array<string, mixed>|null $details
 * @property array<string, mixed>|null $capabilities
 * @property Carbon|null $capabilities_checked_at
 * @property Carbon|null $connected_at
 * @property Carbon|null $disconnected_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SettlementAccount extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<SettlementAccountFactory> */
    use HasFactory, HasUlids;

    /**
     * Booking a payment by hand. The fallback when a brand has connected
     * nothing, and a legitimate permanent choice for organizers who invoice.
     */
    public const string PROVIDER_MANUAL = 'manual';

    /** A brand that deliberately settles nothing through the platform. */
    public const string PROVIDER_NULL = 'null';

    /** Stripe, on this instance's own account (ADR-0058). */
    public const string PROVIDER_STRIPE = 'stripe';

    /** Mollie, against the organizer's own API key (ADR-0039). */
    public const string PROVIDER_MOLLIE = 'mollie';

    /** Unzer, against the organizer's own private key (ADR-0039). */
    public const string PROVIDER_UNZER = 'unzer';

    /**
     * Bank transfer (Vorkasse), chosen by the payer and booked by a person
     * (ADR-0071). `details` holds the brand's bank account.
     */
    public const string PROVIDER_BANK_TRANSFER = 'bank_transfer';

    /**
     * Pay at the entrance (Abendkasse), chosen by the payer and booked at
     * the door (ADR-0071). `details` holds an optional sentence for the payer.
     */
    public const string PROVIDER_ON_SITE = 'on_site';

    /**
     * Spec §8, D-CPN-12: a €0 order — a coupon took the whole price — settles
     * without a provider. Never a `SettlementAccount` row: nobody connects
     * "nothing to pay", and it is never offered. The `Payment` it writes has
     * `settlement_account_id` null. Not `PROVIDER_NULL`, which stands for "no
     * PSP connected" and is swapped for a local checkout in testing.
     */
    public const string PROVIDER_NONE = 'none';

    /**
     * The providers whose pending payment is waiting for a person rather
     * than a webhook (ADR-0071 point 2). Every sweep, gauge and page that
     * asks "is this order awaiting a deferred settlement?" reads this list.
     *
     * @var list<string>
     */
    public const array DEFERRED_PROVIDERS = [
        self::PROVIDER_BANK_TRANSFER,
        self::PROVIDER_ON_SITE,
    ];

    /**
     * ADR-0081: the routes a person settles — a transfer booked, a door
     * payment taken, a legacy order booked by hand. An order with an open
     * payment on one of these is off the clock: no sweep cancels it. Used
     * by the clock rule only — `DEFERRED_PROVIDERS` keeps its own meanings.
     *
     * @var list<string>
     */
    public const array PERSON_SETTLED_PROVIDERS = [
        self::PROVIDER_BANK_TRANSFER,
        self::PROVIDER_ON_SITE,
        self::PROVIDER_MANUAL,
    ];

    /**
     * How much of Stripe's statement descriptor a brand may claim.
     *
     * Stripe caps the account's own prefix plus this suffix at 22 characters
     * together and refuses the charge if they overflow; the prefix cannot be
     * read back since `fetchAccount()` went with Connect (ADR-0058), so the
     * budget is the worst legal case — a 10-character prefix and its
     * separator leave 11, and this keeps 10.
     *
     * Both the enable form and the in-place edit validate against these two
     * constants so the two rules cannot drift apart.
     */
    public const int STATEMENT_DESCRIPTOR_SUFFIX_MAX = 10;

    /**
     * The characters Stripe refuses outright (`<`, `>`, `\`, `"`, `'`), plus
     * its requirement of at least one latin letter.
     */
    public const string STATEMENT_DESCRIPTOR_SUFFIX_PATTERN = '/^[^<>\\\\"\']*[A-Za-z][^<>\\\\"\']*$/';

    protected $fillable = [
        'provider',
        'label',
        'checkout_label',
        'statement_descriptor_suffix',
        'provider_account_id',
        'credentials',
        'details',
        'capabilities',
        'capabilities_checked_at',
        'connected_at',
        'disconnected_at',
    ];

    /**
     * Every account a brand may settle through, oldest connection first
     * (ADR-0046 — the single answer is gone; callers pick or list).
     * `withoutBrandScope()` scoped explicitly (ADR-0010): settlement runs
     * from queue workers and the operator host. `connected_at`/`created_at`
     * are second-precision columns, so two accounts connected within the
     * same second tie on both — `id` breaks the tie deterministically
     * because `HasUlids` mints ULIDs in monotonically increasing order.
     *
     * @return Collection<int, static>
     */
    public static function liveAccountsFor(string $brandId): Collection
    {
        return self::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereNull('disconnected_at')
            ->orderBy('connected_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * What a checkout page needs to list an account and nothing more
     * (0.24.2 A5). Credentials, the provider account id and capabilities are
     * deliberately absent: these columns are what goes into the shared cache.
     *
     * @var list<string>
     */
    public const array DISPLAY_COLUMNS = [
        'id', 'brand_id', 'provider', 'label', 'checkout_label', 'statement_descriptor_suffix',
        'details', 'connected_at', 'disconnected_at', 'created_at', 'updated_at',
    ];

    /**
     * `liveAccountsFor()`'s rows and order, as raw attribute arrays of the
     * display columns: plain scalars, safe for `BrandCache`.
     *
     * @return list<array<string, mixed>>
     */
    public static function displayRowsFor(string $brandId): array
    {
        $rows = self::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereNull('disconnected_at')
            ->orderBy('connected_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(self::DISPLAY_COLUMNS)
            ->map(static fn (self $account): array => $account->getAttributes())
            ->all();

        return array_values($rows);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromDisplayRow(array $row): self
    {
        return (new self)->newFromBuilder($row);
    }

    /**
     * The one live account with this id, fresh and complete: what a write
     * path hands to an adapter. Never from the cache.
     */
    public static function liveAccountFor(string $brandId, string $id): ?static
    {
        return self::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereKey($id)
            ->whereNull('disconnected_at')
            ->first();
    }

    public function isLive(): bool
    {
        return $this->disconnected_at === null;
    }

    /**
     * Live, connected, and — for Stripe — chargeable at all.
     *
     * A Stripe row is the brand's enablement flag since ADR-0058 point 3:
     * there is no connected account and no capability to wait for, so the
     * only extra question is whether this instance can charge — which takes
     * the secret key *and* the webhook signing secret. Without the key the
     * button would fail at Stripe rather than on our page; without the
     * signing secret it would succeed at Stripe and never settle, because the
     * webhook is the only source of settlement truth (ADR-0039 point 2). Resolved from the container at call time rather
     * than injected: this is a model, and the answer changes the moment an
     * operator saves a key.
     */
    public function isOffered(): bool
    {
        if (! $this->isLive() || $this->connected_at === null) {
            return false;
        }

        if ($this->provider === self::PROVIDER_STRIPE) {
            return app(StripeCredentials::class)->configured();
        }

        return true;
    }

    public function checkoutLabel(SettlementAdapter $adapter): string
    {
        if ($this->checkout_label !== null && trim($this->checkout_label) !== '') {
            return $this->checkout_label;
        }

        if ($adapter instanceof ProvidesHostedCheckout || $adapter instanceof ProvidesDeferredSettlement) {
            return $adapter->defaultCheckoutLabel();
        }

        return ucfirst($this->provider);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            // Structured per provider (ADR-0039): {'api_key': …} for Mollie,
            // {'private_key': …} for Unzer; Stripe stores no secret here at
            // all — the instance's own key is operator-level, in
            // `StripeSettings` or the environment (ADR-0058 point 2).
            'credentials' => 'encrypted:array',
            'capabilities' => 'array',
            // ADR-0071 point 6: plain, per provider; shape owned by
            // `BankTransferDetailsData` / `OnSiteDetailsData`.
            'details' => 'array',
            'capabilities_checked_at' => 'datetime',
            'connected_at' => 'datetime',
            'disconnected_at' => 'datetime',
        ];
    }

    protected static function newFactory(): SettlementAccountFactory
    {
        return SettlementAccountFactory::new();
    }
}
