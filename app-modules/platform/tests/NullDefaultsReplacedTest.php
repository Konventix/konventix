<?php

declare(strict_types=1);

use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Dashboard\NoEventTimeline;
use Konventix\Platform\Legal\NoPublicLegalTexts;
use Konventix\Platform\Legal\NoSignupLegalTexts;
use Konventix\Platform\Legal\PublicLegalTexts;
use Konventix\Platform\Legal\SignupLegalTexts;
use Konventix\Platform\Pricing\CouponQuote;
use Konventix\Platform\Pricing\EndPriceCalculator;
use Konventix\Platform\Pricing\NoCouponQuote;
use Konventix\Platform\Pricing\NoEndPrices;
use Konventix\Platform\Pricing\NoPaymentMethodCatalogue;
use Konventix\Platform\Pricing\PaymentMethodCatalogue;
use Konventix\Platform\Rooms\NoRoomActivity;
use Konventix\Platform\Rooms\RoomActivity;
use Konventix\Platform\Sales\EventCapacity;
use Konventix\Platform\Sales\EventTicketTypes;
use Konventix\Platform\Sales\NoEventCapacity;
use Konventix\Platform\Sales\NoEventTicketTypes;
use Konventix\Platform\Seating\NoRowSeating;
use Konventix\Platform\Seating\NoSeatUnitLedger;
use Konventix\Platform\Seating\RowSeating;
use Konventix\Platform\Seating\SeatUnitLedger;
use Konventix\Platform\Sponsors\NoSponsorDisplay;
use Konventix\Platform\Sponsors\SponsorDisplay;

/**
 * Platform declares domain contracts and binds a null default for each with
 * `singletonIf()` (#723). In the full build the owning module's binding wins;
 * the default only ever answers if that module stops binding, and two of the
 * defaults fail OPEN when it does: `NoSignupLegalTexts` lets a signup through
 * with no consent recorded, `NoPublicLegalTexts` prints no privacy link. A
 * module whose binding disappears (renamed contract, deleted `singleton()`)
 * would then degrade silently, so this pins every default as replaced.
 */
it('resolves the real implementation of every contract Platform binds a null default for', function (string $contract, string $default): void {
    expect(app($contract))->not->toBeInstanceOf($default);
})->with([
    'privacy policy links (Compliance)' => [PublicLegalTexts::class, NoPublicLegalTexts::class],
    'signup consent (Compliance)' => [SignupLegalTexts::class, NoSignupLegalTexts::class],
    'room activity (Community)' => [RoomActivity::class, NoRoomActivity::class],
    'end prices (Commerce)' => [EndPriceCalculator::class, NoEndPrices::class],
    'coupons (Commerce)' => [CouponQuote::class, NoCouponQuote::class],
    'payment methods (Commerce)' => [PaymentMethodCatalogue::class, NoPaymentMethodCatalogue::class],
    'seat unit ledger (Registration)' => [SeatUnitLedger::class, NoSeatUnitLedger::class],
    'row seating (Resources)' => [RowSeating::class, NoRowSeating::class],
    'event capacity (Registration)' => [EventCapacity::class, NoEventCapacity::class],
    'event ticket types (Registration)' => [EventTicketTypes::class, NoEventTicketTypes::class],
    'sponsor display (Sponsoring)' => [SponsorDisplay::class, NoSponsorDisplay::class],
    'event timeline (Event)' => [EventTimeline::class, NoEventTimeline::class],
]);
