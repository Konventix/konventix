<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Ticketing;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Konventix\Commerce\Actions\ConnectSettlementAccount;
use Konventix\Commerce\Actions\SaveProductCategory;
use Konventix\Commerce\Actions\UpdateCommerceBrandSettings;
use Konventix\Commerce\Actions\UpdateWaitingRoomSettings;
use Konventix\Commerce\Data\BankTransferDetailsData;
use Konventix\Commerce\Data\CommerceBrandSettingsData;
use Konventix\Commerce\Data\OnSiteDetailsData;
use Konventix\Commerce\Data\SaveProductCategoryData;
use Konventix\Commerce\Data\WaitingRoomSettingsData;
use Konventix\Commerce\Models\CommerceBrandSettings;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Models\WaitingRoomSettings;
use Konventix\Commerce\Settlement\SettlementProviders;
use Konventix\Registration\Actions\CreateEntryCondition;
use Konventix\Registration\Data\EntryConditionData;
use Konventix\Registration\Enums\EntryConditionVerification;
use Konventix\Registration\Models\EntryCondition;

/**
 * What the ticketing slice sets up once for the whole brand, on every run
 * and guarded row by row (exists → skip): the ways to pay, the brand's
 * commerce settings, the waiting room's settings, the shop's categories and
 * the minimum-age entry condition.
 *
 * Only brand-owned rows. The operator's books (`BookkeepingSettings`, the
 * DATEV numbers, ADR-0016/ADR-0040) and the instance's own Stripe key
 * (`stripe_settings`, ADR-0058) belong to the operator and are never
 * written (D-DEMO-06).
 */
final class TicketingSetUp
{
    /**
     * The example IBAN of the German banking industry's documentation:
     * checksum-valid, so the GiroCode and the transfer instructions render,
     * and recognisably not a real account.
     */
    public const string IBAN = 'DE89370400440532013000';

    public const string BIC = 'COBADEFFXXX';

    public const string ACCOUNT_HOLDER = 'Konventix Demo e.V.';

    public const string BANK_NAME = 'Commerzbank';

    /** Days the payer has for a transfer; the demo's "overdue" orders are older than this. */
    public const int PAYMENT_WINDOW_DAYS = 7;

    public function handle(ShowcaseContext $context): void
    {
        $this->settlementAccounts($context);
        $this->brandSettings($context);
        $this->waitingRoom($context);
        $this->categories($context);
        $this->entryCondition($context);
    }

    /**
     * Bank transfer with the details the instructions, the GiroCode and the
     * invoice print; pay at the entrance (the cash desk's orders); and the
     * brand's Stripe flag (ADR-0058 point 3), which carries no secret of its
     * own: the checkout offers it only while this instance holds a Stripe
     * key and webhook secret (`SettlementAccount::isOffered()`), so on an
     * instance without one it stays an unoffered row, and on staging with
     * test keys Frieda can pay with a test card.
     */
    private function settlementAccounts(ShowcaseContext $context): void
    {
        $brandId = (string) $context->brand()->getKey();
        $live = SettlementAccount::liveAccountsFor($brandId)->pluck('provider')->all();

        if (! in_array(SettlementProviders::BANK_TRANSFER, $live, true)) {
            $context->as('commerce')->dispatch(
                ConnectSettlementAccount::class,
                $brandId,
                SettlementProviders::BANK_TRANSFER,
                label: 'Überweisung (Demo-Konto)',
                checkoutLabel: 'Überweisung (Vorkasse)',
                details: (new BankTransferDetailsData(
                    accountHolder: self::ACCOUNT_HOLDER,
                    iban: self::IBAN,
                    bic: self::BIC,
                    bankName: self::BANK_NAME,
                    paymentWindowDays: self::PAYMENT_WINDOW_DAYS,
                ))->toDetails(),
            );
        }

        if (! in_array(SettlementProviders::ON_SITE, $live, true)) {
            $context->as('commerce')->dispatch(
                ConnectSettlementAccount::class,
                $brandId,
                SettlementProviders::ON_SITE,
                label: 'Kasse am Einlass',
                checkoutLabel: 'Bezahlung am Einlass',
                details: (new OnSiteDetailsData(
                    instructions: 'Bezahle bar oder mit Karte an der Kasse am Einlass. Dein Ticket ist ab der Zahlung gültig.',
                ))->toDetails(),
            );
        }

        if (! in_array(SettlementProviders::STRIPE, $live, true)) {
            $context->as('commerce')->dispatch(
                ConnectSettlementAccount::class,
                $brandId,
                SettlementProviders::STRIPE,
                label: 'Stripe',
                checkoutLabel: 'Kreditkarte (Stripe)',
            );
        }
    }

    /**
     * The brand's own commerce card: a week to repay a reversal, and the
     * bank transfer pre-selected where a ticket type leaves the choice to
     * the brand (ADR-0091 point 3). Written once; an operator's later edit
     * stays.
     */
    private function brandSettings(ShowcaseContext $context): void
    {
        if (CommerceBrandSettings::query()->where('brand_id', $context->brand()->getKey())->exists()) {
            return;
        }

        $context->as('commerce')->dispatch(
            UpdateCommerceBrandSettings::class,
            $context->brand(),
            new CommerceBrandSettingsData(
                reversalRepaymentDays: 7,
                defaultPaymentMethod: SettlementProviders::BANK_TRANSFER,
            ),
        );
    }

    /**
     * The waiting room's settings (ADR-0047 point 5), saved but not switched
     * on: with `commerce:waiting-room` active every shop, cart and
     * registration visit of a person without the shop capability queues
     * until the scheduler's minute tick admits it, which on a practice
     * instance reads as a broken shop. An organiser switches it on under the
     * brand's features to practise a rush.
     */
    private function waitingRoom(ShowcaseContext $context): void
    {
        if (WaitingRoomSettings::query()->where('brand_id', $context->brand()->getKey())->exists()) {
            return;
        }

        $context->as('commerce')->dispatch(
            UpdateWaitingRoomSettings::class,
            $context->brand(),
            new WaitingRoomSettingsData(admitPerInterval: 40, admissionTtlMinutes: 20),
        );
    }

    /**
     * The shop's three categories (F5a, D-COM-33), found by slug.
     */
    private function categories(ShowcaseContext $context): void
    {
        $categories = [
            ['name' => TicketingNames::CATEGORY_DRINKS, 'slug' => 'getraenke', 'position' => 1, 'description' => 'Vorbestellen und an der Abholung im Saal abholen.'],
            ['name' => TicketingNames::CATEGORY_SNACKS, 'slug' => 'snacks', 'position' => 2, 'description' => 'Für zwischendurch, frisch an der Abholung.'],
            ['name' => TicketingNames::CATEGORY_MERCH, 'slug' => 'merch', 'position' => 3, 'description' => 'Shirts und Tassen der Demo-LAN.'],
        ];

        foreach ($categories as $category) {
            if (ProductCategory::query()->where('slug', $category['slug'])->exists()) {
                continue;
            }

            $context->as('commerce')->dispatch(
                SaveProductCategory::class,
                $context->brand(),
                null,
                new SaveProductCategoryData(
                    name: $category['name'],
                    slug: $category['slug'],
                    position: $category['position'],
                    description: $category['description'],
                ),
            );
        }
    }

    /**
     * The minimum age (ADR-0066): a box on the form, the ID at the door.
     * Brand-wide and reusable, found by its key.
     */
    private function entryCondition(ShowcaseContext $context): void
    {
        if (EntryCondition::query()->where('key', TicketingNames::CONDITION_MINIMUM_AGE)->exists()) {
            return;
        }

        $context->as('registration')->dispatch(
            CreateEntryCondition::class,
            (string) $context->brand()->getKey(),
            new EntryConditionData(
                id: null,
                eventId: null,
                key: TicketingNames::CONDITION_MINIMUM_AGE,
                name: 'Mindestalter 16 Jahre',
                description: 'Die Demo-LAN ist ab 16. Jüngere kommen nur mit einer Begleitperson, die volljährig ist.',
                assertionText: 'Ich bin zu Beginn der Veranstaltung mindestens 16 Jahre alt oder komme mit einer volljährigen Begleitperson.',
                documentHint: 'Personalausweis oder Reisepass am Einlass zeigen.',
                verification: EntryConditionVerification::DocumentAtDoor,
            ),
        );
    }
}
