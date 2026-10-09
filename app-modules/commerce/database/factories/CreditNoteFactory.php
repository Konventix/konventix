<?php

declare(strict_types=1);

namespace Konventix\Commerce\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\IssueCreditNote;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Enums\TaxTreatment;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Order;
use Konventix\Platform\Data\OperatorSellerData;

/**
 * @extends Factory<CreditNote>
 */
class CreditNoteFactory extends Factory
{
    /** @var class-string<CreditNote> */
    protected $model = CreditNote::class;

    /**
     * No `brand_id` here on purpose: BelongsToBrand stamps it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'invoice_id' => null,
            'credit_note_number' => 'GS-TEST-'.now()->format('Y').'-'.fake()->unique()->numerify('#####'),
            'billing_party' => new BillingPartyData(
                organizationName: fake()->company(),
                recipientName: fake()->name(),
                email: fake()->safeEmail(),
                addressLine: fake()->streetAddress(),
                postalCode: fake()->postcode(),
                city: fake()->city(),
                countryCode: 'DE',
                vatId: null,
            ),
            'seller' => new OperatorSellerData(
                operatorId: (string) Str::ulid(),
                legalName: fake()->company().' e.V.',
                addressLine: fake()->streetAddress(),
                postalCode: fake()->postcode(),
                city: fake()->city(),
                countryCode: 'DE',
                vatId: null,
                taxNumber: null,
                smallBusinessScheme: false,
            ),
            'total_net' => '100.00',
            'total_tax' => '19.00',
            'total_gross' => '119.00',
            'tax_treatment' => TaxTreatment::Standard,
            'currency' => 'EUR',
            'locale' => 'de',
            'reason_code' => IssueCreditNote::REASON_REFUND,
            'reason_note' => null,
            'issued_on' => now(),
        ];
    }
}
