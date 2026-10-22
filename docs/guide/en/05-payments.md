# Payments

Everything lives under **Commerce › Settlement** (`/admin/settlement-accounts`).
Settlement is the operator's job: brand roles cannot be granted it, and brand
teams do not see the page.

Money flows directly from the payer to an account of the operator; Konventix
never holds funds. A brand can offer several payment methods at once; the
checkout lists them as one choice with the brand's default method already
ticked (the **Payment** card on the brand page,
[Setting up a brand](03-setting-up-a-brand.md#payment)), and the payer confirms
it or picks another with one **Continue**.

> Without a connected payment method nobody can buy paid registrations or
> products. Free registrations always work.

## Stripe (card, Apple Pay, Google Pay)

The instance uses **one** Stripe account for all brands.

1. In Stripe, create a webhook endpoint for the URL the console shows on the
   Stripe card.
2. On the Stripe card enter **Secret Key** and **Webhook Signing Secret**,
   optionally the **Publishable Key (optional)**.
3. For each brand that should offer Stripe: **Connect a provider** → Stripe →
   **Enable Stripe**.

Stripe appears at checkout only once both the key *and* the webhook signing
secret are set. Optionally set a **Statement descriptor suffix** per brand so
the card statement names the brand (Stripe allows 22 characters together with
the account prefix — about ten are left for the suffix).

With test keys (`sk_test_…`) you can run the whole flow without real money.

## Other providers

**Connect a provider** also offers:

- **Mollie** (Mollie API key) and **Unzer** (Unzer private key),
- **bank transfer** — the order stays open until you book the payment as
  received,
- **On site** — payment at the box office.

A brand can have one live account connected per provider. Optionally set the
**Checkout button label**.

## Invoice

Invoice is not a provider you connect but a payment method a ticket type can
allow. When it is the only one, everything stays as for an invoice type
before. Beside others, it appears at checkout as the last choice whenever every
item in the cart allows it (a product never does). Whoever picks it gives a
full billing address and gets the invoice with the type's payment terms by
email — the shortest one when several items carry terms. The order stays open
and nothing cancels it automatically; open invoices go through dunning. Book
the payment in the order as you would a bank transfer. When the ticket comes
is the ticket type's decision: with "On payment" only after the booking.

`php artisan commerce:brands-without-payment` lists the brands that have no
payment method at all.

Next: [Roles and users](06-roles-and-users.md).
