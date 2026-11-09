<?php

declare(strict_types=1);

namespace Konventix\Commerce\Mail;

use Konventix\Commerce\Notices\AbandonedCheckoutSummary;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;

/**
 * The wording of every mail this module sends (#722): moved out of
 * `CommerceServiceProvider` without a change of wording or key.
 */
final class CommerceMessageTemplates
{
    /**
     * F5b/F5c (ADR-0087): where the goods of a pickup order are collected and
     * what the guest brings, one block shared by every mail that speaks of the
     * order's pickup — the order confirmation, the bank-transfer confirmation,
     * the payment-received mail, the pickup-code mail and the reminder. Point
     * (or the operator's address), the forfeit note (D-COM-29), the pickup code
     * (or the promise that it follows the payment) and the photo-ID line for
     * 16/18 goods (D-COM-33). Every directive on a line of its own (the Blade
     * trap in `.ai/rules/app-modules-src.md`) and every condition one field
     * and at most one comparison (Messaging's `TemplateOverrideGuard`:
     * `TemplateRegistryTest` round-trips every default through it). Nothing for an order without
     * goods to collect (`fulfillmentType` `none`). Expects `fulfillmentType`,
     * `pickupPointName`, `pickupAddress`, `pickupCode` and `minimumAge`.
     */
    public const string FULFILLMENT_MAIL_DE = <<<'BLADE'
        @if ($fulfillmentType === 'pickup_at_event')
        <p><strong>Abholung bei der Veranstaltung</strong></p>
        @if ($pickupPointName)
        <p>Du holst deine Bestellung bei der Veranstaltung an der Abholstation
        <strong>{{ $pickupPointName }}</strong> ab.</p>
        @else
        <p>Du holst deine Bestellung bei der Veranstaltung ab; die Abholstation
        nennen wir dir rechtzeitig vorher.</p>
        @endif
        <p>Was bis zum Ende der Veranstaltung nicht abgeholt ist, verfällt.</p>
        @endif
        @if ($fulfillmentType === 'pickup')
        <p><strong>Abholung beim Veranstalter</strong></p>
        @if ($pickupAddress)
        <p>Du holst deine Bestellung hier ab: {{ $pickupAddress }}</p>
        @else
        <p>Wo du deine Bestellung abholst, sagt dir der Veranstalter.</p>
        @endif
        @endif
        @if ($fulfillmentType !== 'none')
        @if ($pickupCode)
        <p>Dein Abholcode: <strong>{{ $pickupCode }}</strong><br>
        Zeig ihn bei der Abholung vor oder lass den QR-Code scannen; wer den Code zeigt,
        bekommt die Ware.</p>
        @else
        <p>Deinen Abholcode bekommst du in einer eigenen Mail, sobald deine Bestellung bezahlt ist.</p>
        @endif
        @if ($minimumAge)
        <p>Ein Teil der Ware ist erst ab {{ $minimumAge }} Jahren. Bring bitte einen Ausweis
        mit: Bei der Übergabe wird das Alter geprüft.</p>
        @endif
        @endif

        BLADE;

    public const string FULFILLMENT_MAIL_EN = <<<'BLADE'
        @if ($fulfillmentType === 'pickup_at_event')
        <p><strong>Pickup at the event</strong></p>
        @if ($pickupPointName)
        <p>You collect your order at the event, at the pickup point
        <strong>{{ $pickupPointName }}</strong>.</p>
        @else
        <p>You collect your order at the event; we will tell you the pickup
        point in good time.</p>
        @endif
        <p>Goods not collected by the end of the event are forfeited.</p>
        @endif
        @if ($fulfillmentType === 'pickup')
        <p><strong>Pickup at the organiser</strong></p>
        @if ($pickupAddress)
        <p>You collect your order here: {{ $pickupAddress }}</p>
        @else
        <p>The organiser will tell you where to collect your order.</p>
        @endif
        @endif
        @if ($fulfillmentType !== 'none')
        @if ($pickupCode)
        <p>Your pickup code: <strong>{{ $pickupCode }}</strong><br>
        Show it when you collect, or have the QR code scanned; whoever shows the
        code gets the goods.</p>
        @else
        <p>You will get your pickup code in a separate mail as soon as your order is paid.</p>
        @endif
        @if ($minimumAge)
        <p>Part of the goods is for people aged {{ $minimumAge }} or over. Please bring
        photo ID: the age is checked when the goods are handed over.</p>
        @endif
        @endif

        BLADE;

    /**
     * The invoice mail (SPEC.md "Does not own" — sending is Messaging's;
     * this module only declares what its mail says). The mail is sent in the
     * invoice's own frozen `locale` (ADR-0068 §6), so it always speaks the
     * language of the document it carries — including to an account-less
     * billing party, whose own preference nobody knows.
     *
     * ADR-0048: two template keys, not one branching on `$paid` — a per-
     * brand override of either wording (`TemplateOverride`) then stays a
     * plain template with no conditional of its own. `commerce.invoice-issued`
     * stays the open-invoice wording exactly as before; `commerce.invoice-paid`
     * is the ADR-0048 paid wording. `SendInvoiceMail` picks the key from
     * `Invoice::isPaid()`. See `.ai/rules/app-modules-src.md` for why a
     * template string branching on `@if($paid)…@else…@endif` is fragile
     * regardless: `TemplateRenderer` runs both subject and body through
     * `Blade::render()`, and Blade only recognises a directive glued
     * directly to the preceding/following text as literal words, not a
     * directive boundary.
     */
    public static function register(TemplateRegistry $registry): void
    {
        $registry->register(new MessageTemplate(
            key: 'commerce.invoice-issued',
            subjects: [
                'de' => 'Rechnung {{ $invoiceNumber }} von {{ $sellerName }}',
                'en' => 'Invoice {{ $invoiceNumber }} from {{ $sellerName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo {{ $recipientName }},</p>
                    <p>anbei bekommst du die Rechnung <strong>{{ $invoiceNumber }}</strong>
                    über <strong>{{ $totalGross }} {{ $currency }}</strong>.</p>
                    <p>Bitte begleiche den Betrag bis zum <strong>{{ $dueOn }}</strong>
                    unter Angabe der Rechnungsnummer.</p>
                    <p>Mit freundlichen Grüßen<br>{{ $sellerName }}</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Dear {{ $recipientName }},</p>
                    <p>please find attached invoice <strong>{{ $invoiceNumber }}</strong>
                    for <strong>{{ $totalGross }} {{ $currency }}</strong>.</p>
                    <p>Payment is due by <strong>{{ $dueOn }}</strong>, quoting the
                    invoice number.</p>
                    <p>Kind regards<br>{{ $sellerName }}</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'recipientName' => 'Erika Musterfrau',
                'invoiceNumber' => 'RE-2026-0142',
                'totalGross' => '35.70',
                'currency' => 'EUR',
                'dueOn' => '28.08.2026',
                'sellerName' => 'Konventix Demo GmbH',
            ],
        ));

        $registry->register(new MessageTemplate(
            key: 'commerce.invoice-paid',
            subjects: [
                'de' => 'Deine Rechnung {{ $invoiceNumber }} – bezahlt',
                'en' => 'Your invoice {{ $invoiceNumber }} – paid',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo {{ $recipientName }},</p>
                    <p>vielen Dank für deine Zahlung über <strong>{{ $totalGross }} {{ $currency }}</strong>
                    am <strong>{{ $paidAt }}</strong> via <strong>{{ $paidVia }}</strong>.</p>
                    <p>Anbei bekommst du die Rechnung <strong>{{ $invoiceNumber }}</strong> als Beleg.</p>
                    <p>Mit freundlichen Grüßen<br>{{ $sellerName }}</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Dear {{ $recipientName }},</p>
                    <p>thank you for your payment of <strong>{{ $totalGross }} {{ $currency }}</strong>
                    on <strong>{{ $paidAt }}</strong> via <strong>{{ $paidVia }}</strong>.</p>
                    <p>Please find attached invoice <strong>{{ $invoiceNumber }}</strong> as your receipt.</p>
                    <p>Kind regards<br>{{ $sellerName }}</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'recipientName' => 'Erika Musterfrau',
                'invoiceNumber' => 'RE-2026-0142',
                'totalGross' => '35.70',
                'currency' => 'EUR',
                'paidAt' => '28.08.2026',
                'paidVia' => 'Kreditkarte',
                'sellerName' => 'Konventix Demo GmbH',
            ],
        ));

        // ADR-0048 point 2: a Gutschrift gets a document and a mail, like an
        // invoice. One template covers both reasons (refund/transfer) —
        // `reasonLabelDe`/`reasonLabelEn` carry both words already, so the
        // template body stays branch-free rather than gluing an
        // `@if($reasonCode === ...)` onto the strings this renders from
        // (`.ai/rules/app-modules-src.md`). The refund-specific sentence
        // about the original payment method is guarded on `invoiceNumber`'s
        // sibling condition instead: `SendCreditNoteMail` only ever sets
        // `reasonLabelDe`/`En` to the refund pair when the reason is a
        // refund, and the template checks that string, not a raw code.
        $registry->register(new MessageTemplate(
            key: 'commerce.credit-note-issued',
            subjects: [
                'de' => 'Gutschrift {{ $creditNoteNumber }} von {{ $sellerName }}',
                'en' => 'Credit note {{ $creditNoteNumber }} from {{ $sellerName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo {{ $recipientName }},</p>
                    <p>anbei bekommst du die Gutschrift <strong>{{ $creditNoteNumber }}</strong>
                    über <strong>{{ $totalGross }} {{ $currency }}</strong> vom
                    <strong>{{ $issuedOn }}</strong>, Grund: <strong>{{ $reasonLabelDe }}</strong>.</p>
                    @if ($invoiceNumber)
                    <p>Die Gutschrift bezieht sich auf Rechnung <strong>{{ $invoiceNumber }}</strong>.</p>
                    @endif
                    @if ($reasonLabelDe === 'Erstattung')
                    <p>Der Betrag wird über den ursprünglichen Zahlungsweg erstattet; das
                    dauert je nach Anbieter einige Werktage.</p>
                    @endif
                    <p>Mit freundlichen Grüßen<br>{{ $sellerName }}</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Dear {{ $recipientName }},</p>
                    <p>please find attached credit note <strong>{{ $creditNoteNumber }}</strong>
                    for <strong>{{ $totalGross }} {{ $currency }}</strong> dated
                    <strong>{{ $issuedOn }}</strong>, reason: <strong>{{ $reasonLabelEn }}</strong>.</p>
                    @if ($invoiceNumber)
                    <p>This credit note refers to invoice <strong>{{ $invoiceNumber }}</strong>.</p>
                    @endif
                    @if ($reasonLabelEn === 'Refund')
                    <p>The amount will be refunded via the original payment method; this
                    takes a few business days depending on the provider.</p>
                    @endif
                    <p>Kind regards<br>{{ $sellerName }}</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'recipientName' => 'Erika Musterfrau',
                'creditNoteNumber' => 'GS-2026-0007',
                'totalGross' => '35.70',
                'currency' => 'EUR',
                'issuedOn' => '28.08.2026',
                'reasonLabelDe' => 'Erstattung',
                'reasonLabelEn' => 'Refund',
                'invoiceNumber' => 'RE-2026-0142',
                'sellerName' => 'Konventix Demo GmbH',
            ],
        ));

        // ADR-0048 point 3: a cart checkout's own confirmation — Registration
        // already tells a direct order's registrant their submission went
        // through, so this template exists for `settlesType: 'cart'` only
        // (`SendOrderConfirmationOnOrderPlaced`).
        $registry->register(new MessageTemplate(
            key: 'commerce.order-confirmation',
            subjects: [
                'de' => 'Deine Bestellung {{ $orderNumberShort }}',
                'en' => 'Your order {{ $orderNumberShort }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>vielen Dank für deine Bestellung <strong>{{ $orderNumberShort }}</strong>
                    vom {{ $placedAt }}.</p>
                    <table>
                    <tbody>
                    @foreach ($lines as $line)
                    <tr>
                    <td>{{ $line['label'] }}</td>
                    <td>{{ $line['quantity'] }}×</td>
                    <td>{{ $line['lineGross'] }} {{ $currency }}</td>
                    </tr>
                    @endforeach
                    </tbody>
                    </table>
                    @if ($subtotalGross)
                    <p>Zwischensumme: {{ $subtotalGross }} {{ $currency }}</p>
                    @foreach ($coupons as $coupon)
                    <p>Rabatt ({{ $coupon['code'] }}): −{{ $coupon['discountGross'] }} {{ $currency }}</p>
                    @endforeach
                    @endif
                    <p>Gesamt: <strong>{{ $totalGross }} {{ $currency }}</strong></p>

                    BLADE.self::FULFILLMENT_MAIL_DE.<<<'BLADE'
                    @if ($reservationUntil)
                    <p>Deine Reservierung gilt bis {{ $reservationUntil }} — schließ die
                    Zahlung bis dahin ab.</p>
                    @endif
                    @if ($payUrl)
                    <p><a href="{{ $payUrl }}">Jetzt bezahlen</a></p>
                    @endif
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>thank you for your order <strong>{{ $orderNumberShort }}</strong>
                    placed on {{ $placedAt }}.</p>
                    <table>
                    <tbody>
                    @foreach ($lines as $line)
                    <tr>
                    <td>{{ $line['label'] }}</td>
                    <td>{{ $line['quantity'] }}×</td>
                    <td>{{ $line['lineGross'] }} {{ $currency }}</td>
                    </tr>
                    @endforeach
                    </tbody>
                    </table>
                    @if ($subtotalGross)
                    <p>Subtotal: {{ $subtotalGross }} {{ $currency }}</p>
                    @foreach ($coupons as $coupon)
                    <p>Discount ({{ $coupon['code'] }}): −{{ $coupon['discountGross'] }} {{ $currency }}</p>
                    @endforeach
                    @endif
                    <p>Total: <strong>{{ $totalGross }} {{ $currency }}</strong></p>

                    BLADE.self::FULFILLMENT_MAIL_EN.<<<'BLADE'
                    @if ($reservationUntil)
                    <p>Your reservation holds until {{ $reservationUntil }} — please
                    complete payment before then.</p>
                    @endif
                    @if ($payUrl)
                    <p><a href="{{ $payUrl }}">Pay now</a></p>
                    @endif
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'recipientName' => 'Erika Musterfrau',
                'orderNumberShort' => 'A1B2C3',
                'placedAt' => '28.08.2026',
                'lines' => [
                    ['label' => 'Tagesticket', 'quantity' => 2, 'lineGross' => '30.00'],
                ],
                'currency' => 'EUR',
                'subtotalGross' => '30.00',
                'coupons' => [
                    ['code' => 'FRUEHBUCHER', 'discountGross' => '5.00'],
                ],
                'totalGross' => '25.00',
                'reservationUntil' => '28.08.2026 18:00',
                'ordersUrl' => 'https://example.test/my/orders',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'payUrl' => 'https://example.test/cart',
                'fulfillmentType' => 'pickup_at_event',
                'pickupPointName' => 'Infopoint',
                'pickupAddress' => null,
                'pickupCode' => 'K7QM-4XWD',
                'minimumAge' => 16,
            ],
        ));

        // ADR-0071 point 5, spec §5.1: how to pay by transfer — the text
        // block is the accessible form (ADR-0055 point 3), the PDF and the
        // GiroCode ride as attachments. Contractual: no topic, no opt-out.
        // `SendSettlementInstructions` sends it.
        $registry->register(new MessageTemplate(
            key: 'commerce.order-confirmation-bank-transfer',
            subjects: [
                'de' => 'Deine Bestellung {{ $orderNumberShort }} – so bezahlst du per Überweisung',
                'en' => 'Your order {{ $orderNumberShort }} – how to pay by bank transfer',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>vielen Dank für deine Bestellung <strong>{{ $orderNumberShort }}</strong>.
                    Sie ist vorgemerkt. Bitte überweise den Betrag auf dieses Konto:</p>
                    <table>
                    <tbody>
                    <tr><td>Kontoinhaber</td><td><strong>{{ $accountHolder }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $iban }}</strong></td></tr>
                    @if ($bic)
                    <tr><td>BIC</td><td>{{ $bic }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankName }}</td></tr>
                    <tr><td>Betrag</td><td><strong>{{ $amount }} {{ $currency }}</strong></td></tr>
                    @if ($dueOn)
                    <tr><td>Zahlbar bis</td><td><strong>{{ $dueOn }}</strong></td></tr>
                    @endif
                    <tr><td>Verwendungszweck</td><td><strong>{{ $purpose }}</strong></td></tr>
                    </tbody>
                    </table>
                    <p>Gib bitte genau diesen Verwendungszweck an, damit wir deine Zahlung
                    zuordnen können.</p>
                    @if ($giroCodeAttached)
                    <p>Im Anhang findest du einen GiroCode (girocode.svg), den deine
                    Banking-App scannen kann.</p>
                    @endif
                    @if ($invoiceNumber)
                    <p>Deine Rechnung <strong>{{ $invoiceNumber }}</strong> liegt dieser Mail bei.</p>
                    @endif
                    @if ($fulfillmentType === 'none')
                    <p>Dein Ticket bekommst du, sobald die Überweisung bei uns eingegangen ist.</p>
                    @endif

                    BLADE.self::FULFILLMENT_MAIL_DE.<<<'BLADE'
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>thank you for your order <strong>{{ $orderNumberShort }}</strong>.
                    It is held for you. Please transfer the amount to this account:</p>
                    <table>
                    <tbody>
                    <tr><td>Account holder</td><td><strong>{{ $accountHolder }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $iban }}</strong></td></tr>
                    @if ($bic)
                    <tr><td>BIC</td><td>{{ $bic }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankName }}</td></tr>
                    <tr><td>Amount</td><td><strong>{{ $amount }} {{ $currency }}</strong></td></tr>
                    @if ($dueOn)
                    <tr><td>Pay by</td><td><strong>{{ $dueOn }}</strong></td></tr>
                    @endif
                    <tr><td>Payment reference</td><td><strong>{{ $purpose }}</strong></td></tr>
                    </tbody>
                    </table>
                    <p>Please quote exactly this payment reference so we can match your
                    payment.</p>
                    @if ($giroCodeAttached)
                    <p>The attached GiroCode (girocode.svg) can be scanned by your banking
                    app.</p>
                    @endif
                    @if ($invoiceNumber)
                    <p>Your invoice <strong>{{ $invoiceNumber }}</strong> is attached.</p>
                    @endif
                    @if ($fulfillmentType === 'none')
                    <p>Your ticket follows once the transfer has reached us.</p>
                    @endif

                    BLADE.self::FULFILLMENT_MAIL_EN.<<<'BLADE'
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'recipientName' => 'Erika Musterfrau',
                'accountHolder' => 'SXLAN e.V.',
                'iban' => 'DE89 3704 0044 0532 0130 00',
                'bic' => 'COBADEFFXXX',
                'bankName' => 'Commerzbank',
                'amount' => '119.00',
                'currency' => 'EUR',
                'dueOn' => '08.10.2026',
                'purpose' => 'KVX-2026-00042',
                'invoiceNumber' => 'KVX-2026-00042',
                'giroCodeAttached' => true,
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'ordersUrl' => 'https://example.test/my/orders',
                'fulfillmentType' => 'none',
                'pickupPointName' => null,
                'pickupAddress' => null,
                'pickupCode' => null,
                'minimumAge' => null,
            ],
        ));

        // ADR-0071 point 7: the payment reminder, sent only when a person
        // clicks (#359's console) — the same block as the confirmation.
        $registry->register(new MessageTemplate(
            key: 'commerce.payment-reminder',
            subjects: [
                'de' => 'Erinnerung: Zahlung zu Bestellung {{ $orderNumberShort }} noch offen',
                'en' => 'Reminder: payment for order {{ $orderNumberShort }} still open',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>zu deiner Bestellung <strong>{{ $orderNumberShort }}</strong> haben wir noch
                    keinen Zahlungseingang gefunden. Falls du schon überwiesen hast, kannst du
                    diese Mail ignorieren. Sonst überweise den Betrag bitte auf dieses Konto:</p>
                    <table>
                    <tbody>
                    <tr><td>Kontoinhaber</td><td><strong>{{ $accountHolder }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $iban }}</strong></td></tr>
                    @if ($bic)
                    <tr><td>BIC</td><td>{{ $bic }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankName }}</td></tr>
                    <tr><td>Betrag</td><td><strong>{{ $amount }} {{ $currency }}</strong></td></tr>
                    @if ($dueOn)
                    <tr><td>Zahlbar bis</td><td><strong>{{ $dueOn }}</strong></td></tr>
                    @endif
                    <tr><td>Verwendungszweck</td><td><strong>{{ $purpose }}</strong></td></tr>
                    </tbody>
                    </table>
                    @if ($invoiceNumber)
                    <p>Deine Rechnung <strong>{{ $invoiceNumber }}</strong> liegt noch einmal bei.</p>
                    @endif
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>we have not yet received the payment for your order
                    <strong>{{ $orderNumberShort }}</strong>. If you have already transferred it,
                    please ignore this mail. Otherwise please transfer the amount to this account:</p>
                    <table>
                    <tbody>
                    <tr><td>Account holder</td><td><strong>{{ $accountHolder }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $iban }}</strong></td></tr>
                    @if ($bic)
                    <tr><td>BIC</td><td>{{ $bic }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankName }}</td></tr>
                    <tr><td>Amount</td><td><strong>{{ $amount }} {{ $currency }}</strong></td></tr>
                    @if ($dueOn)
                    <tr><td>Pay by</td><td><strong>{{ $dueOn }}</strong></td></tr>
                    @endif
                    <tr><td>Payment reference</td><td><strong>{{ $purpose }}</strong></td></tr>
                    </tbody>
                    </table>
                    @if ($invoiceNumber)
                    <p>Your invoice <strong>{{ $invoiceNumber }}</strong> is attached again.</p>
                    @endif
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'recipientName' => 'Erika Musterfrau',
                'accountHolder' => 'SXLAN e.V.',
                'iban' => 'DE89 3704 0044 0532 0130 00',
                'bic' => null,
                'bankName' => 'Commerzbank',
                'amount' => '119.00',
                'currency' => 'EUR',
                'dueOn' => '08.10.2026',
                'purpose' => 'KVX-2026-00042',
                'invoiceNumber' => null,
                'giroCodeAttached' => true,
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'ordersUrl' => 'https://example.test/my/orders',
            ],
        ));

        // Spec §5.2: pay at the entrance — the amount and the reference to
        // give at the desk. No ticket and no invoice exist yet, and the
        // template names neither. Contractual, no topic.
        $registry->register(new MessageTemplate(
            key: 'commerce.order-confirmation-on-site',
            subjects: [
                'de' => 'Deine Bestellung {{ $orderNumberShort }} – Zahlung am Eingang',
                'en' => 'Your order {{ $orderNumberShort }} – pay at the entrance',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>vielen Dank für deine Bestellung <strong>{{ $orderNumberShort }}</strong>.
                    Sie ist vorgemerkt; du bezahlst am Eingang
                    <strong>{{ $amount }} {{ $currency }}</strong>.</p>
                    <p>Nenn an der Kasse deine Bestellnummer <strong>{{ $reference }}</strong>.</p>
                    @if ($instructions)
                    <p>{{ $instructions }}</p>
                    @endif
                    <p>Dein Ticket bekommst du, sobald du am Eingang bezahlt hast.</p>
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>thank you for your order <strong>{{ $orderNumberShort }}</strong>.
                    It is held for you; you pay <strong>{{ $amount }} {{ $currency }}</strong>
                    at the entrance.</p>
                    <p>Give your order number <strong>{{ $reference }}</strong> at the desk.</p>
                    @if ($instructions)
                    <p>{{ $instructions }}</p>
                    @endif
                    <p>Your ticket is issued once you have paid at the entrance.</p>
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'recipientName' => 'Erika Musterfrau',
                'amount' => '119.00',
                'currency' => 'EUR',
                'reference' => 'A1B2C3D4',
                'instructions' => 'Kasse im Foyer, ab 16 Uhr.',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'ordersUrl' => 'https://example.test/my/orders',
            ],
        ));

        // Spec §5.1, ruling A1: an open invoice the payer already holds,
        // now paid — by transfer, or by card or at the door after a switch
        // (`SendPaymentReceivedMailOnOrderPaid`). Contractual, no topic.
        $registry->register(new MessageTemplate(
            key: 'commerce.payment-received',
            subjects: [
                'de' => 'Zahlung zu Bestellung {{ $orderNumberShort }} eingegangen',
                'en' => 'Payment for order {{ $orderNumberShort }} received',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>deine Zahlung über <strong>{{ $amount }} {{ $currency }}</strong> zur
                    Bestellung <strong>{{ $orderNumberShort }}</strong> ist am
                    <strong>{{ $receivedOn }}</strong> bei uns eingegangen
                    ({{ $paidVia }}). Vielen Dank!</p>
                    @if ($invoiceNumber)
                    <p>Deine Rechnung <strong>{{ $invoiceNumber }}</strong> ist damit bezahlt.</p>
                    @endif
                    <p>Enthält deine Bestellung ein Ticket, bekommst du es gleich in einer
                    eigenen Mail.</p>

                    BLADE.self::FULFILLMENT_MAIL_DE.<<<'BLADE'
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>your payment of <strong>{{ $amount }} {{ $currency }}</strong> for order
                    <strong>{{ $orderNumberShort }}</strong> reached us on
                    <strong>{{ $receivedOn }}</strong> ({{ $paidVia }}). Thank you!</p>
                    @if ($invoiceNumber)
                    <p>Your invoice <strong>{{ $invoiceNumber }}</strong> is now paid.</p>
                    @endif
                    <p>If your order includes a ticket, it follows in a separate mail.</p>

                    BLADE.self::FULFILLMENT_MAIL_EN.<<<'BLADE'
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'recipientName' => 'Erika Musterfrau',
                'amount' => '119.00',
                'currency' => 'EUR',
                'receivedOn' => '02.10.2026',
                'paidVia' => 'Überweisung (Vorkasse)',
                'invoiceNumber' => 'KVX-2026-00042',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'ordersUrl' => 'https://example.test/my/orders',
                'fulfillmentType' => 'pickup_at_event',
                'pickupPointName' => 'Infopoint',
                'pickupAddress' => null,
                'pickupCode' => 'K7QM-4XWD',
                'minimumAge' => null,
            ],
        ));

        // F5c (D-COM-22, ADR-0087 point 5): the mail a pickup order's payer gets
        // the moment the order is paid — whichever way it was paid, which the
        // other payment mails do not all cover (a card payment gets the
        // invoice mail only) — with the code in the text and its QR attached
        // (`SendPickupCodeMailOnOrderPaid`). The block in the middle is the
        // one every pickup mail shares. Contractual: it carries what the guest
        // needs to collect what they paid for, so no topic and no opt-out.
        $registry->register(new MessageTemplate(
            key: 'commerce.pickup-code',
            subjects: [
                'de' => 'Dein Abholcode zu Bestellung {{ $orderNumberShort }}',
                'en' => 'Your pickup code for order {{ $orderNumberShort }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>deine Bestellung <strong>{{ $orderNumberShort }}</strong> ist bezahlt. Hier
                    steht, wie du sie abholst.</p>
                    @if ($eventName)
                    <p>Veranstaltung: <strong>{{ $eventName }}</strong>
                    @if ($eventStartsAt)
                    ({{ $eventStartsAt }})
                    @endif
                    </p>
                    @endif
                    <table>
                    <tbody>
                    @foreach ($lines as $line)
                    <tr>
                    <td>{{ $line['label'] }}</td>
                    <td>{{ $line['quantity'] }}×</td>
                    </tr>
                    @endforeach
                    </tbody>
                    </table>

                    BLADE.self::FULFILLMENT_MAIL_DE.<<<'BLADE'
                    @if ($qrContentId)
                    <p><img src="cid:{{ $qrContentId }}" alt="QR-Code zum Abholcode {{ $pickupCode }}" width="200" height="200"></p>
                    @endif
                    <p>Den QR-Code findest du auch auf der Bestellseite.</p>
                    <p><a href="{{ $orderUrl }}">Bestellung mit QR-Code ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>your order <strong>{{ $orderNumberShort }}</strong> is paid. Here is how you
                    collect it.</p>
                    @if ($eventName)
                    <p>Event: <strong>{{ $eventName }}</strong>
                    @if ($eventStartsAt)
                    ({{ $eventStartsAt }})
                    @endif
                    </p>
                    @endif
                    <table>
                    <tbody>
                    @foreach ($lines as $line)
                    <tr>
                    <td>{{ $line['label'] }}</td>
                    <td>{{ $line['quantity'] }}×</td>
                    </tr>
                    @endforeach
                    </tbody>
                    </table>

                    BLADE.self::FULFILLMENT_MAIL_EN.<<<'BLADE'
                    @if ($qrContentId)
                    <p><img src="cid:{{ $qrContentId }}" alt="QR code for pickup code {{ $pickupCode }}" width="200" height="200"></p>
                    @endif
                    <p>You will also find the QR code on the order page.</p>
                    <p><a href="{{ $orderUrl }}">View order with QR code</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'recipientName' => 'Erika Musterfrau',
                'fulfillmentType' => 'pickup_at_event',
                'pickupPointName' => 'Infopoint',
                'pickupAddress' => null,
                'pickupCode' => 'K7QM-4XWD',
                'minimumAge' => 16,
                'lines' => [
                    ['label' => 'Club-Mate 0,5 l', 'quantity' => 6],
                ],
                'eventName' => 'SX31',
                'eventStartsAt' => '20.11.2026 16:00 CET',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'ordersUrl' => 'https://example.test/my/orders',
                // A preview cannot resolve `cid:`.
                'qrContentId' => null,
            ],
        ));

        // F5c (D-COM-32): the morning before the event, to everybody who
        // still has goods to collect (`RemindPickupOrders`). Transactional,
        // like the mail above: it repeats the code and the forfeit note of an
        // order somebody paid for, so it carries no topic and no opt-out.
        $registry->register(new MessageTemplate(
            key: 'commerce.pickup-reminder',
            subjects: [
                'de' => 'Erinnerung: Deine Bestellung {{ $orderNumberShort }} wartet auf dich',
                'en' => 'Reminder: your order {{ $orderNumberShort }} is waiting for you',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    @if ($eventName)
                    <p>morgen ist <strong>{{ $eventName }}</strong>
                    @if ($eventStartsAt)
                    (Beginn: {{ $eventStartsAt }})
                    @endif
                    — und deine Vorbestellung <strong>{{ $orderNumberShort }}</strong> wartet auf die
                    Abholung.</p>
                    @else
                    <p>morgen ist die Veranstaltung — und deine Vorbestellung
                    <strong>{{ $orderNumberShort }}</strong> wartet auf die Abholung.</p>
                    @endif
                    <p>Das ist noch abzuholen:</p>
                    <table>
                    <tbody>
                    @foreach ($openLines as $line)
                    <tr>
                    <td>{{ $line['label'] }}</td>
                    <td>{{ $line['quantity'] }}×</td>
                    </tr>
                    @endforeach
                    </tbody>
                    </table>

                    BLADE.self::FULFILLMENT_MAIL_DE.<<<'BLADE'
                    @if ($qrContentId)
                    <p><img src="cid:{{ $qrContentId }}" alt="QR-Code zum Abholcode {{ $pickupCode }}" width="200" height="200"></p>
                    @endif
                    <p>Den QR-Code findest du auch auf der Bestellseite.</p>
                    <p><a href="{{ $orderUrl }}">Bestellung mit QR-Code ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hello {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    @if ($eventName)
                    <p><strong>{{ $eventName }}</strong> is tomorrow
                    @if ($eventStartsAt)
                    (starts {{ $eventStartsAt }})
                    @endif
                    — and your pre-order <strong>{{ $orderNumberShort }}</strong> is waiting to be
                    collected.</p>
                    @else
                    <p>The event is tomorrow — and your pre-order
                    <strong>{{ $orderNumberShort }}</strong> is waiting to be collected.</p>
                    @endif
                    <p>Still to collect:</p>
                    <table>
                    <tbody>
                    @foreach ($openLines as $line)
                    <tr>
                    <td>{{ $line['label'] }}</td>
                    <td>{{ $line['quantity'] }}×</td>
                    </tr>
                    @endforeach
                    </tbody>
                    </table>

                    BLADE.self::FULFILLMENT_MAIL_EN.<<<'BLADE'
                    @if ($qrContentId)
                    <p><img src="cid:{{ $qrContentId }}" alt="QR code for pickup code {{ $pickupCode }}" width="200" height="200"></p>
                    @endif
                    <p>You will also find the QR code on the order page.</p>
                    <p><a href="{{ $orderUrl }}">View order with QR code</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'recipientName' => 'Erika Musterfrau',
                'fulfillmentType' => 'pickup_at_event',
                'pickupPointName' => 'Infopoint',
                'pickupAddress' => null,
                'pickupCode' => 'K7QM-4XWD',
                'minimumAge' => 16,
                'openLines' => [
                    ['label' => 'Club-Mate 0,5 l', 'quantity' => 4],
                ],
                'eventName' => 'SX31',
                'eventStartsAt' => '20.11.2026 16:00 CET',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'ordersUrl' => 'https://example.test/my/orders',
                // A preview cannot resolve `cid:`.
                'qrContentId' => null,
            ],
        ));

        // ADR-0048 point 3: a failed attempt explained to the payer, with a
        // link back to wherever they can try again
        // (`SendPaymentFailedMailOnPaymentFailed`).
        $registry->register(new MessageTemplate(
            key: 'commerce.payment-failed',
            subjects: [
                'de' => 'Zahlung zu Bestellung {{ $orderNumberShort }} fehlgeschlagen',
                'en' => 'Payment for order {{ $orderNumberShort }} failed',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>deine Zahlung zur Bestellung <strong>{{ $orderNumberShort }}</strong>
                    ist fehlgeschlagen. {{ $reason }}</p>
                    @if ($payBy)
                    <p>Bitte schließ die Zahlung bis {{ $payBy }} ab — danach wird die
                    Bestellung storniert und das Reservierte wieder freigegeben.</p>
                    @endif
                    <p><a href="{{ $retryUrl }}">Zahlung erneut versuchen</a></p>
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>your payment for order <strong>{{ $orderNumberShort }}</strong>
                    failed. {{ $reason }}</p>
                    @if ($payBy)
                    <p>Please complete the payment by {{ $payBy }} — after that the order is
                    cancelled and what it held goes back on sale.</p>
                    @endif
                    <p><a href="{{ $retryUrl }}">Try payment again</a></p>
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3',
                'reason' => 'Die Karte wurde abgelehnt.',
                'retryUrl' => 'https://example.test/pay/A1B2C3',
                'ordersUrl' => 'https://example.test/my/orders',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'payBy' => '08.09.2026 18:00',
            ],
        ));

        // ADR-0057 point 8: money that had settled left again, explained to
        // the payer with the deadline of point 4 and the link back to paying
        // (`SendPaymentReversedMailOnPaymentReversed`). `reasonDe`/`reasonEn`
        // arrive as finished sentences, so this template never branches on
        // the reason — the raw bank or network code never reaches the payer, because
        // "the mail informs, it does not accuse".
        // The bank details appear when the brand offers transfer (ADR-0071
        // point 6, #188). That is the one `@if ($bankTransfer)` branch here
        // and in `commerce.payment-reversed-manual`: whether a brand offers
        // transfer is a fact of the brand, not a second kind of reversal, so
        // it does not earn a key variant of its own (two keys would become
        // four). The reference is the order reference, never the paid
        // invoice of the payment that left (`openInvoiceOf()`).
        $registry->register(new MessageTemplate(
            key: 'commerce.payment-reversed',
            subjects: [
                'de' => 'Zahlung zu Bestellung {{ $orderNumberShort }} wurde zurückgebucht',
                'en' => 'Payment for order {{ $orderNumberShort }} was reversed',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>der Betrag von <strong>{{ $amount }} {{ $currency }}</strong> zur
                    Bestellung <strong>{{ $orderNumberShort }}</strong> wurde zurückgebucht.
                    {{ $reasonDe }}</p>
                    <p>Deine Bestellung bleibt bestehen. Bitte gleich den Betrag bis zum
                    <strong>{{ $dueOn }}</strong> aus.</p>
                    <p><a href="{{ $payUrl }}">Jetzt bezahlen</a></p>
                    @if ($bankTransfer)
                    <p>Du kannst den Betrag auch überweisen:</p>
                    <table>
                    <tbody>
                    <tr><td>Kontoinhaber</td><td><strong>{{ $bankTransfer['accountHolder'] }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $bankTransfer['ibanGrouped'] }}</strong></td></tr>
                    @if ($bankTransfer['bic'])
                    <tr><td>BIC</td><td>{{ $bankTransfer['bic'] }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankTransfer['bankName'] }}</td></tr>
                    <tr><td>Betrag</td><td><strong>{{ $bankTransfer['amount'] }} {{ $bankTransfer['currency'] }}</strong></td></tr>
                    <tr><td>Verwendungszweck</td><td><strong>{{ $bankTransfer['purpose'] }}</strong></td></tr>
                    </tbody>
                    </table>
                    @endif
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>the amount of <strong>{{ $amount }} {{ $currency }}</strong> for order
                    <strong>{{ $orderNumberShort }}</strong> was reversed. {{ $reasonEn }}</p>
                    <p>Your order stands. Please settle the amount by
                    <strong>{{ $dueOn }}</strong>.</p>
                    <p><a href="{{ $payUrl }}">Pay now</a></p>
                    @if ($bankTransfer)
                    <p>You can also pay the amount by bank transfer:</p>
                    <table>
                    <tbody>
                    <tr><td>Account holder</td><td><strong>{{ $bankTransfer['accountHolder'] }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $bankTransfer['ibanGrouped'] }}</strong></td></tr>
                    @if ($bankTransfer['bic'])
                    <tr><td>BIC</td><td>{{ $bankTransfer['bic'] }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankTransfer['bankName'] }}</td></tr>
                    <tr><td>Amount</td><td><strong>{{ $bankTransfer['amount'] }} {{ $bankTransfer['currency'] }}</strong></td></tr>
                    <tr><td>Payment reference</td><td><strong>{{ $bankTransfer['purpose'] }}</strong></td></tr>
                    </tbody>
                    </table>
                    @endif
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'amount' => '119.00',
                'currency' => 'EUR',
                'reasonDe' => 'Die Bank meldet, dass das Konto zum Zeitpunkt der Abbuchung nicht ausreichend gedeckt war.',
                'reasonEn' => 'The bank reports that the account did not have sufficient funds at the time of the debit.',
                'dueOn' => '14.09.2026',
                'payUrl' => 'https://example.test/pay/A1B2C3D4',
                'ordersUrl' => 'https://example.test/my/orders',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'bankTransfer' => [
                    'accountHolder' => 'SXLAN e.V.',
                    'iban' => 'DE89370400440532013000',
                    'ibanGrouped' => 'DE89 3704 0044 0532 0130 00',
                    'bic' => 'COBADEFFXXX',
                    'bankName' => 'Commerzbank',
                    'amount' => '119.00',
                    'currency' => 'EUR',
                    'dueOn' => null,
                    'purpose' => 'A1B2C3D4',
                    'purposeIsInvoiceNumber' => false,
                ],
            ],
        ));

        // The same fact for an order that cannot be repaid online: a cart
        // order, because `CheckoutController` is addressed by registration
        // ULID and repaying a reversed cart is a follow-up. Its own key
        // rather than an `@if ($payUrl)` branch — keeping the templates
        // free of branches keeps a per-brand `TemplateOverride` simple too
        // (`.ai/rules/app-modules-src.md`), the same split
        // `commerce.invoice-issued`/`commerce.invoice-paid` draws. The one
        // exception is the `@if ($bankTransfer)` block above (#188).
        $registry->register(new MessageTemplate(
            key: 'commerce.payment-reversed-manual',
            subjects: [
                'de' => 'Zahlung zu Bestellung {{ $orderNumberShort }} wurde zurückgebucht',
                'en' => 'Payment for order {{ $orderNumberShort }} was reversed',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>der Betrag von <strong>{{ $amount }} {{ $currency }}</strong> zur
                    Bestellung <strong>{{ $orderNumberShort }}</strong> wurde zurückgebucht.
                    {{ $reasonDe }}</p>
                    <p>Deine Bestellung bleibt bestehen; der Betrag ist bis zum
                    <strong>{{ $dueOn }}</strong> erneut offen. Eine Online-Zahlung ist für
                    diese Bestellung derzeit nicht möglich — der Veranstalter kann eine
                    Überweisung oder eine Zahlung vor Ort verbuchen.</p>
                    @if ($bankTransfer)
                    <p>Du kannst den Betrag auch überweisen:</p>
                    <table>
                    <tbody>
                    <tr><td>Kontoinhaber</td><td><strong>{{ $bankTransfer['accountHolder'] }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $bankTransfer['ibanGrouped'] }}</strong></td></tr>
                    @if ($bankTransfer['bic'])
                    <tr><td>BIC</td><td>{{ $bankTransfer['bic'] }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankTransfer['bankName'] }}</td></tr>
                    <tr><td>Betrag</td><td><strong>{{ $bankTransfer['amount'] }} {{ $bankTransfer['currency'] }}</strong></td></tr>
                    <tr><td>Verwendungszweck</td><td><strong>{{ $bankTransfer['purpose'] }}</strong></td></tr>
                    </tbody>
                    </table>
                    @endif
                    <p><a href="{{ $orderUrl }}">Bestellung ansehen</a></p>
                    <p><a href="{{ $ordersUrl }}">Meine Bestellungen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>the amount of <strong>{{ $amount }} {{ $currency }}</strong> for order
                    <strong>{{ $orderNumberShort }}</strong> was reversed. {{ $reasonEn }}</p>
                    <p>Your order stands; the amount is owed again by
                    <strong>{{ $dueOn }}</strong>. Paying online is not available for this
                    order at the moment — the organizer can book a bank transfer or a
                    payment at the door.</p>
                    @if ($bankTransfer)
                    <p>You can also pay the amount by bank transfer:</p>
                    <table>
                    <tbody>
                    <tr><td>Account holder</td><td><strong>{{ $bankTransfer['accountHolder'] }}</strong></td></tr>
                    <tr><td>IBAN</td><td><strong>{{ $bankTransfer['ibanGrouped'] }}</strong></td></tr>
                    @if ($bankTransfer['bic'])
                    <tr><td>BIC</td><td>{{ $bankTransfer['bic'] }}</td></tr>
                    @endif
                    <tr><td>Bank</td><td>{{ $bankTransfer['bankName'] }}</td></tr>
                    <tr><td>Amount</td><td><strong>{{ $bankTransfer['amount'] }} {{ $bankTransfer['currency'] }}</strong></td></tr>
                    <tr><td>Payment reference</td><td><strong>{{ $bankTransfer['purpose'] }}</strong></td></tr>
                    </tbody>
                    </table>
                    @endif
                    <p><a href="{{ $orderUrl }}">View order</a></p>
                    <p><a href="{{ $ordersUrl }}">My orders</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'orderNumberShort' => 'A1B2C3D4',
                'amount' => '119.00',
                'currency' => 'EUR',
                'reasonDe' => 'Die Bank meldet, dass das Konto zum Zeitpunkt der Abbuchung nicht ausreichend gedeckt war.',
                'reasonEn' => 'The bank reports that the account did not have sufficient funds at the time of the debit.',
                'dueOn' => '14.09.2026',
                'ordersUrl' => 'https://example.test/my/orders',
                'orderUrl' => 'https://example.test/my/orders/01K5MZ6V4N8YQ2W3J7R9T1X0AB',
                'bankTransfer' => [
                    'accountHolder' => 'SXLAN e.V.',
                    'iban' => 'DE89370400440532013000',
                    'ibanGrouped' => 'DE89 3704 0044 0532 0130 00',
                    'bic' => 'COBADEFFXXX',
                    'bankName' => 'Commerzbank',
                    'amount' => '119.00',
                    'currency' => 'EUR',
                    'dueOn' => null,
                    'purpose' => 'A1B2C3D4',
                    'purposeIsInvoiceNumber' => false,
                ],
            ],
        ));

        // ADR-0048 point 3: one template for every shop-operator notice on
        // the `commerce.operations` topic — `title`/`detail`/`url` are
        // already composed where the notice is raised
        // (`NotifyOperatorsOnStockExhausted`, `NotifyOperatorsOnPaymentFailed`,
        // `NotifyOperatorsOnPaymentReversalRecorded`,
        // `NotifyOperatorsOnPaymentUnapplied`, and `ReconcilePayments`), so
        // this stays branch-free regardless of `kind` — ADR-0057 point 8's
        // new kinds needed no template change at all. Since 0.37.0 the chains
        // send it (`Notices\OperationsNotices`, D-NTF-09), and Messaging adds
        // the acknowledgement link to the mail (D-NTF-04).
        $registry->register(new MessageTemplate(
            key: 'commerce.operations-notice',
            subjects: [
                'de' => '{{ $title }}',
                'en' => '{{ $title }}',
            ],
            bodies: [
                'de' => '<p>{{ $detail }}</p><p><a href="{{ $url }}">In der Konsole öffnen</a></p>',
                'en' => '<p>{{ $detail }}</p><p><a href="{{ $url }}">Open in the console</a></p>',
            ],
            defaultLocale: 'en',
            sample: [
                'title' => 'Lager leer: Tagesticket',
                'detail' => 'Das Kontingent für Tagesticket ist ausverkauft.',
                'url' => 'https://example.test/admin/products',
            ],
        ));

        // D-NTF-08 (#649 AP5): the 08:00 summary of abandoned checkouts
        // (`Notices\AbandonedCheckoutSummary`), to stage 1 of the
        // `commerce.checkout-abandoned` chain, only on a day there were any.
        $registry->register(new MessageTemplate(
            key: AbandonedCheckoutSummary::TEMPLATE,
            subjects: [
                'de' => 'Abgebrochene Checkouts: {{ $count }} seit der letzten Zusammenfassung',
                'en' => 'Abandoned checkouts: {{ $count }} since the last summary',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>seit der letzten Zusammenfassung wurden {{ $count }} Checkouts abgebrochen, zusammen {{ $totalDe }}. Niemand wurde dazu einzeln benachrichtigt.</p>
                    @if ($repeatedBuyers)
                    <p>Diese Käufer haben mehrfach abgebrochen und seitdem nichts gekauft:</p>
                    <ul>
                    @foreach ($repeatedBuyers as $buyer)
                        <li>{{ $buyer['name'] ?? 'Unbekannter Käufer' }}: {{ $buyer['checkouts'] }} abgebrochene Checkouts, {{ $buyer['attempts'] }} Zahlversuche</li>
                    @endforeach
                    </ul>
                    @else
                    <p>Niemand hat mehrfach abgebrochen, ohne danach zu kaufen.</p>
                    @endif
                    <p><a href="{{ $url }}">Abgebrochene Checkouts in der Konsole ansehen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>since the last summary {{ $count }} checkouts were abandoned, worth {{ $totalEn }} together. Nobody was notified about them one by one.</p>
                    @if ($repeatedBuyers)
                    <p>These buyers abandoned repeatedly and have bought nothing since:</p>
                    <ul>
                    @foreach ($repeatedBuyers as $buyer)
                        <li>{{ $buyer['name'] ?? 'Unknown buyer' }}: {{ $buyer['checkouts'] }} abandoned checkouts, {{ $buyer['attempts'] }} payment attempts</li>
                    @endforeach
                    </ul>
                    @else
                    <p>Nobody abandoned repeatedly without buying afterwards.</p>
                    @endif
                    <p><a href="{{ $url }}">See the abandoned checkouts in the console</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'count' => 4,
                'totalDe' => '476,00 €',
                'totalEn' => '€476.00',
                'repeatedBuyers' => [
                    ['name' => 'Erika Mustermann', 'checkouts' => 2, 'attempts' => 5],
                ],
                'url' => 'https://example.test/admin/orders?view=abandoned',
            ],
        ));

        $registry->register(new MessageTemplate(
            key: 'commerce.coupon-issued',
            subjects: [
                'de' => 'Dein Rabattcode: {{ $couponName }}',
                'en' => 'Your coupon code: {{ $couponName }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hallo {{ $recipientName }},</p>
                    @else
                    <p>Hallo,</p>
                    @endif
                    <p>für dich gibt es einen persönlichen Rabatt: <strong>{{ $couponName }}</strong> – {{ __($summary, $summaryValues) }}.</p>
                    <p>Dein Code: <strong>{{ $code }}</strong></p>
                    @isset($validUntil)
                    <p>Er gilt bis zum {{ $validUntil }}.</p>
                    @endisset
                    <p>Löse ihn im Warenkorb ein. Er ist an dein Konto gebunden und funktioniert nur für dich.</p>
                    @isset($url)
                    <p><a href="{{ $url }}">Deine Rabatte ansehen</a></p>
                    @endisset
                    BLADE,
                'en' => <<<'BLADE'
                    @if ($recipientName)
                    <p>Hi {{ $recipientName }},</p>
                    @else
                    <p>Hello,</p>
                    @endif
                    <p>here is a personal discount for you: <strong>{{ $couponName }}</strong> – {{ __($summary, $summaryValues) }}.</p>
                    <p>Your code: <strong>{{ $code }}</strong></p>
                    @isset($validUntil)
                    <p>It is valid until {{ $validUntil }}.</p>
                    @endisset
                    <p>Apply it in your cart. It is bound to your account and works only for you.</p>
                    @isset($url)
                    <p><a href="{{ $url }}">See your coupons</a></p>
                    @endisset
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'recipientName' => 'Erika',
                'couponName' => 'Summer LAN regulars',
                'summary' => ':percent % off',
                'summaryValues' => ['percent' => '15'],
                'code' => 'K7M2QX9TPA',
                'validUntil' => '31.12.2026',
                'url' => 'https://lan.example.test/my/coupons',
            ],
        ));
    }
}
