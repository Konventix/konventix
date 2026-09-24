# ADR-0072: SumUp is a booking method, not an integration

**Status:** proposed (2026-09-24, decision by the operator on 2026-09-24;
settles the SumUp criterion of #260 and #162 Stufe 2)

## Context

The club takes card payments at the Abendkasse on a SumUp reader. Two issues
carried the open question "terminal-only or API" (#162 Stufe 2, #260). The
operator asked for a lightweight integration for the Abendkasse scenario.

What SumUp offers, read from developer.sumup.com on 2026-09-24:

- **Cloud API for the Solo reader** (`POST
  /v0.1/merchants/{merchant_code}/readers/{reader_id}/checkout`): a server
  creates a checkout on a paired reader, the payer taps, and SumUp sends an
  HTTPS POST to the request's `return_url` when the transaction reaches a
  final state (`event_type: solo.transaction.updated`, `payload.status:
  successful|failed`, `payload.client_transaction_id`). Requires a Solo
  reader on firmware 3.3.38.0 or newer, reader and application both online,
  an API key plus an affiliate key, and a publicly reachable callback URL.
  This would fit ADR-0039's webhook-confirmed model: the POS creates the
  reader checkout, the callback settles the Payment.
- **Hosted online checkout** (`POST /v0.1/checkouts` with `hosted_checkout:
  {enabled: true}` → `hosted_checkout_url`): a SumUp-hosted page with card,
  Apple Pay and Google Pay, 30-minute session, status fetched back or via
  webhooks. This would be a fourth online PSP adapter beside Stripe and
  Mollie, at online fees.
- **Air and 3G readers** speak Bluetooth to the SumUp app only. There is no
  server-side API to start or observe a transaction on them.

The club runs an Air/3G reader, or the app alone. The Cloud API is therefore
not available to it today, and the hosted checkout would duplicate what the
Stripe pay link already does at the door.

## Decision

1. **SumUp is the label of a booking method.** A door payment taken on the
   SumUp terminal is booked in Konventix as `PaymentMethod::CardTerminal`
   ("Kartenterminal (SumUp)") on the order's `on_site` Payment, with the
   terminal's transaction code as `reference` so the bookkeeping export can
   be matched against SumUp's own transaction report. No SumUp credentials,
   no SDK, no webhook route, nothing that can fail at the door.

2. **The lightweight card option at the door is the pay link as a QR
   code.** The POS screen renders the order's existing pay link
   (`Settlement\PayLink`) as a QR; the payer pays on their own phone through
   Stripe's hosted page and the webhook settles the order like any online
   sale. This needs no reader at all and reuses every path that exists.

3. **Two future tiers are recorded, not built.** (a) Cloud API on a Solo
   reader: a `sumup_reader` provider whose POS booking creates the reader
   checkout and whose `return_url` callback is the settlement truth — the
   ADR-0039 shape, one adapter, one webhook route, added to
   `WEBHOOK_PROVIDERS`. It becomes worth doing when the club owns a Solo and
   the door has reliable Wi-Fi. (b) Hosted online checkout: a fourth online
   adapter, worth doing only if SumUp's online fees beat Stripe's for the
   club. Neither is scheduled.

### Alternatives rejected

- **Build the Cloud API integration now.** The reader the club owns cannot
  use it. Rejected until the hardware changes.
- **SumUp hosted checkout as an online provider.** Duplicates Stripe
  Checkout at online fees and adds an adapter to maintain. Rejected as a
  default; kept as tier (b).
- **A provider `sumup` distinct from `on_site`.** It would make the payer
  choose a terminal brand at online checkout, which they cannot; the choice
  at checkout is "pay at the entrance", the terminal is a fact of the
  booking. Rejected: SumUp is a method, `on_site` is the provider.

## Consequences

- `#260` drops its "SumUp Terminal-only vs API" criterion (decided here) and
  keeps cash book and day close.
- The bookkeeping export shows `Vor Ort` as provider and `Kartenterminal
  (SumUp)` or `Bar` as method; SumUp's fee is the club's cost on SumUp's
  own statement (ADR-0007), never a line on an invoice.
- If the club buys a Solo, tier (a) is the next ADR's implementation, not a
  reopening of this one.
