# Abandoned checkouts

Someone who clicks a ticket type, is sent on to pay and then closes the window
never ordered anything. Up to version 0.36 that still looked like a cancelled
order and triggered urgent mails to every admin. Since 0.37.0 such a case is an
**abandoned checkout**: a status of its own, hidden in the lists, with no mails
to you or to the buyer, and deleted after 30 days. This page belongs to
[Commerce (commerce)](commerce.md) and [Registration (registration)](registration.md).

**Always on** (part of Commerce and Registration).

## Who works with it

- **Brand Admin** and **Shop Manager** see orders, and with them the brand's
  abandoned checkouts.
- Whoever may manage registrations also sees them in the registration list.
- **Guests** see their own under **My orders**.
- The daily summary goes to stage 1 of the notification chain (by default the
  operator admins), see
  [Notifications and on-call](../09-notifications-and-on-call.md).

## What counts as abandoned

A checkout is abandoned when the order was open and none of it was ever more
than someone looking at a payment page:

- Nothing was paid, and there is no invoice and no credit note.
- Nobody booked, or waits to book, a payment (bank transfer, payment on site).
- Every payment attempt ended without the buyer failing: the payment page
  expired (Stripe, Mollie, Unzer), the buyer cancelled there or opened a new
  payment page for the same order straight away. Or there was no attempt at all.

The order is abandoned once the grace period of about an hour is over. The
registration and its quota are released at the same time.

A **real failure** (the card was declined, the payment failed) is not an
abandonment: the order stays **Cancelled**, you are told through the
notification chain, and the buyer gets at most one mail per order.

## Where to find them

- **Commerce › Orders**: the list hides abandoned checkouts by default. In the
  **Orders** filter pick **Abandoned checkouts**. The order carries the status
  **Checkout abandoned**.
- An event's **Registrations**: the list hides never-paid registrations that a
  cart ended. In the **Checkout** filter pick **Abandoned checkouts**.
- **My orders** (guests): a link **Show abandoned checkouts** when there are any.
- Statistics do not count them as cancelled; the metrics count them separately.

## What buyers and the team no longer get

- **Buyers**: no "payment failed" mail, no "registration cancelled" mail for a cart
  that was never paid, no receipt mail for the registration and no order
  confirmation before they have paid with a payment provider. After payment the
  registration confirmation and the invoice arrive as before. Bank transfer,
  invoice, payment on site and approval flows do not change.
- **Team**: no urgent mail and no inbox notice per abandonment. Instead there is
  a summary at 08:00 (the brand's timezone): the count, the total, and buyers who
  abandoned at least twice (or tried to pay at least three times) and bought
  nothing since, with a link to the list. A day without abandonments brings no
  mail.

## Everyday tasks

**Check whether somebody needs help** — Open the summary or **Commerce › Orders**
with the filter **Abandoned checkouts**. Someone who abandoned repeatedly and
bought nothing may have had a payment problem; write to them and point to
another payment method.

**Book a payment that did arrive after all** — Open the abandoned order and book
the payment as you would on a cancelled order ([Commerce](commerce.md)). Money
that arrives later lands as an unapplied payment and is reported to you.

## Good to know

- **Abandoned checkouts are deleted after 30 days**: the order with its lines,
  payment attempts and cart, and the never-paid registration. Nothing is deleted
  if money arrived (even unapplied), an invoice or credit note exists, or the
  registration was ever confirmed. The 30 days lie past the period in which the
  payment reconciliation still asks the provider.
- After the update to 0.37.0 the technical team runs a one-off conversion:
  orders that used to end as cancelled but were really abandonments move to
  **Checkout abandoned**. See [`docs/operations.md`](../../../operations.md).
- Someone who buys again straight after an abandonment has two orders: the
  abandoned one and the paid one. Only the paid one counts.

## Further reading

- [Commerce (commerce)](commerce.md), [Registration (registration)](registration.md)
- [Notifications and on-call](../09-notifications-and-on-call.md)
- For developers: [`app-modules/commerce/SPEC.md`](../../../../app-modules/commerce/SPEC.md),
  [ADR-0094](../../../decisions/0094-an-abandoned-checkout-is-not-an-order.md)
