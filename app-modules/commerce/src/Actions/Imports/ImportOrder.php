<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions\Imports;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Data\Imports\ImportOrderData;
use Konventix\Commerce\Data\TaxCalculationData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Exceptions\ImportProblemException;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Tax\TaxCalculator;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Imports\BatchItemResult;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorSettings;

/**
 * One external purchase as one paid order of the buyer's account (the order
 * part of the Eventula migration): lines reference the attendees' imported
 * registrations, the totals come from `TaxCalculator` with the brand's §19
 * flag and must equal what the source says was paid (`gross_mismatch`, 422,
 * nothing written), plus exactly one succeeded payment. The order carries
 * the legacy marker (#295), so it never draws an invoice number, refunds or
 * reconciles. It is written directly: no `OrderPaid`, hence no invoice and
 * no mail.
 *
 * Time and import context are the controller's: `BatchRunner` wraps the
 * item's transaction in `ImportClock::at(at)`, so `created_at`/`updated_at`
 * are already the purchase time.
 *
 * Ruling: one purchase per ticket. A line whose registration already sits on
 * another order refuses the item as `409 registration_already_settled`
 * (checked inside the claim, so a repeat of the very same order is still
 * `existing`). The same registration twice in one order is a validation error.
 *
 * DryRunSafe: rows only; nothing here dispatches an event, queues or sends.
 */
final class ImportOrder implements AuthorizingAction, DryRunSafe
{
    public const string ENTITY = 'commerce.order';

    /** Owned by Identity's ImportAccount; Commerce may not import it (ADR-0004). */
    public const string ACCOUNT_ENTITY = 'identity.account';

    /** Owned by Registration's ImportRegistration; Commerce may only import its Events. */
    public const string REGISTRATION_ENTITY = 'registration.registration';

    public function __construct(
        private readonly TaxCalculator $taxCalculator,
        private readonly OperatorSettings $operatorSettings,
        private readonly ExternalReferences $refs,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    public function handle(Brand $brand, string $source, ImportOrderData $data, int $index): BatchItemResult
    {
        $brandId = (string) $brand->getKey();

        $payerId = $this->refs->find($source, self::ACCOUNT_ENTITY, $data->payer, $brandId)
            ?? throw new ModelNotFoundException("The account [{$data->payer}] has not been imported.");

        $registrationIds = [];
        foreach ($data->lines as $line) {
            $id = $this->refs->find($source, self::REGISTRATION_ENTITY, $line->registration, $brandId)
                ?? throw ImportProblemException::registrationNotImported($line->registration);

            if (in_array($id, $registrationIds, true)) {
                throw ValidationException::withMessages(['lines' => "The registration [{$line->registration}] appears twice."]);
            }
            $registrationIds[] = $id;
        }

        $calculation = $this->taxCalculator->calculate(
            lines: array_map(fn ($line): array => [
                'label' => $line->label,
                'quantity' => 1,
                'unit_amount_net' => $this->cents($line->unitAmountNet),
                'tax_class' => $line->taxClass,
            ], array_values($data->lines)),
            operatorSmallBusinessScheme: $this->operatorSettings->sellerForBrand($brandId)->smallBusinessScheme,
            billingVatId: null,
            billingCountryCode: null,
        );

        $expected = $this->cents($data->expectedGross);
        if ((string) $calculation->totalGross !== $expected) {
            throw ImportProblemException::grossMismatch($expected, (string) $calculation->totalGross);
        }

        $claim = $this->refs->claim($source, self::ENTITY, $data->reference, $brandId, function () use ($brand, $source, $data, $payerId, $registrationIds, $calculation): string {
            // Two purchases sharing a registration take different claim locks, so
            // serialise on the registrations themselves, in sorted order (no deadlock).
            $locks = $registrationIds;
            sort($locks);
            foreach ($locks as $registrationId) {
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['order-import-registration|'.$registrationId]);
            }

            foreach ($registrationIds as $position => $registrationId) {
                if (OrderLine::query()->where('settles_kind', 'registration')->where('settles_ref', $registrationId)->exists()) {
                    throw ImportProblemException::registrationAlreadySettled($data->lines[$position]->registration);
                }
            }

            return $this->create($brand, $source, $data, $payerId, $registrationIds, $calculation);
        });

        return $claim->created
            ? BatchItemResult::created($index, $claim->id, $data->reference)
            : BatchItemResult::existing($index, $claim->id, $data->reference);
    }

    /**
     * The data class's regex already guarantees a decimal; this makes the
     * two-decimal string both sides of the gross check compare on.
     *
     * @return numeric-string
     */
    private function cents(string $amount): string
    {
        return is_numeric($amount) ? bcadd($amount, '0', 2) : throw ValidationException::withMessages(['amount' => 'Not a decimal amount.']);
    }

    /**
     * @param  list<string>  $registrationIds
     */
    private function create(Brand $brand, string $source, ImportOrderData $data, string $payerId, array $registrationIds, TaxCalculationData $calculation): string
    {
        $at = CarbonImmutable::parse($data->at)->utc();
        $cartId = (string) Str::ulid();

        // Like LegacyOrderTest: an imported order is a finished cart, not a settlement request.
        $order = new Order([
            'settles_type' => 'cart',
            'settles_id' => $cartId,
            'request_key' => $cartId,
            'payer_user_id' => $payerId,
            'billing_party' => null,
            'status' => OrderStatus::Paid,
            'currency' => 'EUR',
            'total_net' => $calculation->totalNet,
            'total_tax' => $calculation->totalTax,
            'total_gross' => $calculation->totalGross,
            'tax_treatment' => $calculation->treatment,
            'price_display' => 'gross',
            'paid_at' => $at,
            'legacy_source' => $source,
            'legacy_reference' => $data->reference,
        ]);
        $order->forceFill(['brand_id' => $brand->getKey()])->save();

        foreach ($calculation->lines as $index => $calculated) {
            $line = new OrderLine([
                'order_id' => $order->id,
                'position' => $index + 1,
                'label' => $calculated->label,
                'settles_kind' => 'registration',
                'settles_ref' => $registrationIds[$index],
                'quantity' => $calculated->quantity,
                'unit_amount_net' => $calculated->unitAmountNet,
                'tax_class' => $calculated->taxClass,
                'tax_rate' => $calculated->taxRate,
                'line_net' => $calculated->lineNet,
                'line_tax' => $calculated->lineTax,
                'line_gross' => $calculated->lineGross,
            ]);
            $line->forceFill(['brand_id' => $brand->getKey()])->save();
        }

        $payment = new Payment([
            'order_id' => $order->id,
            'settlement_account_id' => null,
            'provider' => $data->provider,
            'status' => PaymentStatus::Succeeded,
            'amount' => $calculation->totalGross,
            'currency' => 'EUR',
            // NULL keeps ReconcilePayments and the provider look-ups away from it.
            'external_id' => null,
            'provider_transaction_id' => $data->transactionId,
            'received_at' => $at,
        ]);
        $payment->forceFill(['brand_id' => $brand->getKey()])->save();

        return (string) $order->id;
    }
}
