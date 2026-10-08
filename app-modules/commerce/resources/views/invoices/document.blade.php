{{--
    The visual half of the hybrid ZUGFeRD invoice (ADR-0031). Rendered by
    dompdf, so: table layout, inline CSS, no flexbox/grid, no external
    assets. Everything printed here comes from the immutable Invoice
    snapshot — never from live Order/Registration/Operator data — so the
    document re-renders identically for as long as the row exists.

    Semantic theming (ADR-0008) deliberately does not apply: an invoice is a
    legal document with fixed, print-oriented styling, not a themed brand
    surface.

    @var Konventix\Commerce\Models\Invoice $invoice
    @var Konventix\Commerce\Models\Order $order
    @var Konventix\Commerce\Coupons\OrderDiscounts|null $discounts
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Invoice :number', ['number' => $invoice->invoice_number]) }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10pt; color: #111; margin: 0; }
        .page { padding: 24pt 32pt; }
        .sender-line { font-size: 7pt; color: #555; border-bottom: 0.5pt solid #999; padding-bottom: 2pt; margin-bottom: 8pt; }
        .addresses { width: 100%; margin-bottom: 24pt; }
        .addresses td { vertical-align: top; }
        h1 { font-size: 14pt; margin: 0 0 12pt 0; }
        .meta { font-size: 9pt; color: #333; }
        table.lines { width: 100%; border-collapse: collapse; margin-top: 12pt; }
        table.lines th { text-align: left; font-size: 8pt; text-transform: uppercase; letter-spacing: 0.05em; color: #555; border-bottom: 1pt solid #111; padding: 4pt 6pt; }
        table.lines td { padding: 5pt 6pt; border-bottom: 0.5pt solid #ccc; }
        .num { text-align: right; white-space: nowrap; }
        table.totals { margin-top: 8pt; margin-left: auto; border-collapse: collapse; }
        table.totals td { padding: 3pt 6pt; }
        table.totals tr.grand td { border-top: 1pt solid #111; font-weight: bold; }
        .tax-note { margin-top: 16pt; font-size: 9pt; }
        .terms { margin-top: 16pt; font-size: 9pt; }
        table.transfer { width: 100%; margin-top: 8pt; border: 0.5pt solid #999; border-collapse: collapse; font-size: 9pt; }
        table.transfer td { vertical-align: top; padding: 6pt 8pt; }
        .footer { margin-top: 32pt; font-size: 7.5pt; color: #555; border-top: 0.5pt solid #999; padding-top: 6pt; }
    </style>
</head>
<body>
<div class="page">
    @php
        $seller = $invoice->seller;
        $party = $invoice->billing_party;
        // In the document's own locale (ADR-0068 §6): the renderer runs this
        // template inside Locales::within($document->locale).
        $money = fn (string $amount): string => \Konventix\Commerce\Documents\DocumentNumberFormat::money($amount, $invoice->currency);
        $rate = fn (string $rate): string => \Konventix\Commerce\Documents\DocumentNumberFormat::rate($rate);
    @endphp

    <div class="sender-line">
        {{ $seller->legalName }} · {{ $seller->addressLine }} · {{ $seller->postalCode }} {{ $seller->city }}
    </div>

    <table class="addresses">
        <tr>
            <td style="width: 60%;">
                @if ($party->organizationName)<strong>{{ $party->organizationName }}</strong><br>@endif
                @if ($party->recipientName){{ $party->recipientName }}<br>@endif
                @if ($party->addressLine){{ $party->addressLine }}<br>@endif
                @if ($party->postalCode || $party->city){{ $party->postalCode }} {{ $party->city }}<br>@endif
                @if ($party->countryCode && $party->countryCode !== 'DE'){{ $party->countryCode }}@endif
            </td>
            <td style="width: 40%;" class="meta">
                <strong>{{ $seller->legalName }}</strong><br>
                {{ $seller->addressLine }}<br>
                {{ $seller->postalCode }} {{ $seller->city }}<br>
                @if ($seller->vatId){{ __('VAT ID: :id', ['id' => $seller->vatId]) }}<br>@endif
                @if ($seller->taxNumber){{ __('Tax number: :number', ['number' => $seller->taxNumber]) }}<br>@endif
            </td>
        </tr>
    </table>

    <h1>{{ __('Invoice :number', ['number' => $invoice->invoice_number]) }}</h1>
    <div class="meta">
        {{ __('Invoice date: :date', ['date' => $dates->date($invoice->issued_on)]) }} ·
        {{ __('Date of supply equals invoice date') }} ·
        @if ($invoice->isPaid())
            {{ __('Paid on: :date', ['date' => $dates->date($invoice->paid_at)]) }}
        @else
            {{ __('Due on: :date', ['date' => $dates->date($invoice->due_on)]) }}
        @endif
        @if ($party->vatId)<br>{{ __('Recipient’s VAT ID: :id', ['id' => $party->vatId]) }}@endif
    </div>

    <table class="lines">
        <thead>
        <tr>
            <th style="width: 6%;">{{ __('No.') }}</th>
            <th>{{ __('Item') }}</th>
            <th class="num" style="width: 10%;">{{ __('Quantity') }}</th>
            <th class="num" style="width: 16%;">{{ __('Unit price (net)') }}</th>
            <th class="num" style="width: 10%;">{{ __('VAT') }}</th>
            <th class="num" style="width: 16%;">{{ __('Total (net)') }}</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($order->lines as $line)
            <tr>
                <td>{{ $line->position }}</td>
                <td>{{ $line->label }}</td>
                <td class="num">{{ $line->quantity }}</td>
                <td class="num">{{ $money($line->unit_amount_net) }}</td>
                <td class="num">{{ $rate($line->tax_rate) }}</td>
                {{-- Spec §11: the list amount; the discount rows below take it
                     down to what was charged, and the net total sums those. --}}
                <td class="num">{{ $money(bcadd((string) $line->line_net, (string) $line->discount_net, 2)) }}</td>
            </tr>
            @foreach (isset($discounts) ? $discounts->forLine((string) $line->getKey()) : [] as $discount)
                <tr>
                    <td></td>
                    <td colspan="4" style="padding-left: 14pt; color: #555;">− {{ __('Discount (:code)', ['code' => $discount->code]) }}</td>
                    <td class="num" style="color: #555;">−{{ $money($discount->discountNet) }}</td>
                </tr>
            @endforeach
        @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr>
            <td>{{ __('Net total') }}</td>
            <td class="num">{{ $money($invoice->total_net) }}</td>
        </tr>
        @if ($invoice->tax_treatment === Konventix\Commerce\Enums\TaxTreatment::Standard)
            <tr>
                <td>{{ __('Value added tax') }}</td>
                <td class="num">{{ $money($invoice->total_tax) }}</td>
            </tr>
        @endif
        <tr class="grand">
            <td>{{ __('Invoice total') }}</td>
            <td class="num">{{ $money($invoice->total_gross) }}</td>
        </tr>
    </table>

    @if ($invoice->isPaid())
        <p class="tax-note">{{ __('Paid on :date via :method.', ['date' => $dates->date($invoice->paid_at), 'method' => $invoice->paid_via]) }}</p>
    @endif

    @if ($invoice->tax_treatment === Konventix\Commerce\Enums\TaxTreatment::SmallBusiness)
        <p class="tax-note">{{ __('No VAT is charged under § 19 UStG.') }}</p>
    @elseif ($invoice->tax_treatment === Konventix\Commerce\Enums\TaxTreatment::ReverseCharge)
        <p class="tax-note">
            {{ __('Reverse charge: the recipient is liable for the VAT (§ 13b UStG).') }}
            {{-- The English statement stays on every non-English document:
                 a reverse-charge recipient is by definition abroad. --}}
            @unless (str_starts_with(app()->getLocale(), 'en'))
                <br>Reverse charge — VAT liability shifts to the recipient.
            @endunless
        </p>
    @endif

    @unless ($invoice->isPaid())
        <p class="terms">
            {{ __('Payable by :date, quoting the invoice number.', ['date' => $dates->date($invoice->due_on)]) }}
        </p>

        @if ($invoice->payee_account !== null)
            {{-- ADR-0071 point 5: where to transfer to, from the row's own
                 snapshot; the GiroCode encodes exactly these lines. --}}
            <table class="transfer">
                <tr>
                    <td>
                        <strong>{{ __('Bank details for the transfer') }}</strong><br>
                        {{ __('Account holder') }}: {{ $invoice->payee_account->accountHolder }}<br>
                        IBAN: {{ $invoice->payee_account->ibanGrouped() }}<br>
                        @if ($invoice->payee_account->bic !== null)
                            BIC: {{ $invoice->payee_account->bic }}<br>
                        @endif
                        {{ __('Bank name') }}: {{ $invoice->payee_account->bankName }}<br>
                        {{ __('Amount') }}: {{ $money($invoice->total_gross) }}<br>
                        {{ __('Payment reference') }}: {{ $invoice->invoice_number }}
                    </td>
                    @if (($giroCode ?? null) !== null)
                        <td style="width: 32%; text-align: center;">
                            <img src="{{ $giroCode }}" alt="GiroCode" style="width: 104pt; height: 104pt;"><br>
                            <span style="font-size: 7.5pt; color: #555;">{{ __('Scan with a banking app to fill in the transfer.') }}</span>
                        </td>
                    @endif
                </tr>
            </table>
        @endif
    @endunless

    <div class="footer">
        {{ $seller->legalName }} · {{ $seller->addressLine }} · {{ $seller->postalCode }} {{ $seller->city }}
        @if ($seller->vatId) · {{ __('VAT ID :id', ['id' => $seller->vatId]) }}@endif
        @if ($seller->taxNumber) · {{ __('Tax no. :number', ['number' => $seller->taxNumber]) }}@endif
    </div>
</div>
</body>
</html>
