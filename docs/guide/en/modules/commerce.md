# Commerce (commerce)

Commerce is the money: what was ordered, what it costs, what is paid and what is still open. It covers orders with invoices and credit notes, coupons, a shop for merchandise, drinks and snacks including pickup, the cash desk at the entrance and the bookkeeping export. Konventix never holds money: payments go straight to the operator's account.

**Always on** — part of every brand's core and cannot be switched off (see [Setting up a brand](../03-setting-up-a-brand.md#modules)).

## Who works with it

- **Brand Admin**: view orders, book payments, refund, coupons, products, pickups, cash desk.
- **Shop Manager**: products, categories, waiting room and viewing orders; no booking, refunds or coupons.
- **Operator Admin**: **Settlement** (payment providers) and **Bookkeeping**.
- **Guests**: shop, cart, paying, **My orders**, **My coupons**.

## Where to find it

- **Commerce › Products**, **Product categories**, **Orders**, **Settlement**, **Bookkeeping**, **Coupons**.
- On an event's dashboard: the card **Revenue & open payments** with the links **Pickups** (once there are pickup orders) and **Cash desk**.
- Public: **Shop** (`/shop`, in the menu once a product is published), **Cart** (`/cart`); in the account menu **My orders** and **My coupons**.

## Key terms

- **Order** — one purchase from a registration or the cart. Status: **Pending**, **Paid**, **Cancelled**, **Checkout abandoned**, **Refunded**, **Payment reversed**.
- **Invoice** and **Credit note** — Konventix issues both; a refund produces a credit note.
- **Abandoned checkout** — someone began to pay and stopped, and nothing went wrong. It does not show in the order list, triggers no mails and is deleted after 30 days: [Abandoned checkouts](abandoned-checkouts.md).
- **Coupon** — a discount with a **Shared code**, **Single-use codes** or **Personal codes**; **Kind**: **Percent**, **Price each** or **Amount**.
- **Pickup** — goods ordered in advance that guests collect at the hall plan's pickup point.
- **Waiting room** — a queue in front of shop and registration under heavy load.

## Everyday tasks

**Book a bank transfer**

**Commerce › Orders**, section **Awaiting settlement**, open the order, **Book payment**. If someone pays late, **Send reminder** and **Extend deadline** help.

**Create a coupon**

1. **Commerce › Coupons › New coupon**: **Name (shown to buyers)**, **Kind**, **Validity and limits**, **What it applies to**, **Who may use it**.
2. In the **Codes** tab set a **Shared code**, create **Single-use codes** with **Generate** or send **Personal codes** with **Issue codes**. The **Redemptions** tab shows who used it.

**Hand out goods for pickup**

On the product choose the **Event**, set **Fulfillment** to **Pickup at the event** and tick **Published**. Only people with a ticket to that event can order, and the published hall plan needs exactly one **Pickup point**. Under **Pickups** you pack with the **Picking list** and hand over by pickup code.

## Good to know

- Online payments (card and similar) stay open for about an hour, then the order expires. For **Bank transfer (prepayment)** and **On site** a due date is shown that is never enforced automatically: you cancel overdue ones yourself with **Cancel all overdue bank transfers**. Overdue invoices are checked daily and move to the next dunning level after 7, 21 and 42 days.
- **Refund order** sends the money back through the provider and produces a credit note. If a ticket of the order is already checked in, the refund is blocked.
- For orders over 250 € without a **Billing address** the order shows **Address needed**; without an address there is no invoice yet.
- With the **Waiting room** switched on, all visitors queue in front of shop, cart and registration form; people who may manage products never do. **Admitted per batch** and **Admission window (minutes)** are set on the brand page's **Waiting room** card.
- The **Cash desk** only serves orders that wait at the door for their payment (**Take cash** or **Book card payment**); walk-ins without an order come later.
- Calling off an event refunds nothing by itself ([Event](event.md)).

## Try it on the demo brand

- **Commerce › Orders** for **Demo-LAN Vorverkauf**: orders in every state (paid, cancelled, refunded, open). Emil's **Sitzplatz** waits for his transfer under **Awaiting settlement**; his **Early Bird** on invoice is overdue and dunned. One overdue bank transfer belongs to a member: it counts as overdue but is never dunned.
- **Commerce › Coupons**: **Vorverkauf 10 %** (active, code `DEMO10`), **Sommerfest** (expired) and **Helferdank** (single-use codes, one redeemed).
- **Demo-LAN Live** has a shop with drinks, snacks and merch, pickup orders in every state (**Pickups**) and on-site sales at the **Cash desk**. At **Demo-Turniertag (abgesagt)** there are 20 registrations and twelve paid orders: eleven are refunded, one is still paid.
- As Frieda you can buy with a Stripe test card: the test instance runs Stripe with test keys ([Demo brand and test instance](../08-demo-brand-and-test-instance.md), [Payments](../05-payments.md)). Bank transfer and paying at the entrance are on offer too.
- The brand's **Waiting room** is set up but switched off: its card is under **Platform › Brands › Konventix Demo** (operator only). Switch it on only if you want to try it.

## Further reading

- [Payments](../05-payments.md), [Registration](registration.md), [Admission](admission.md), [Resources](resources.md), [Messaging](messaging.md)
- [Roles and users](../06-roles-and-users.md)
- For developers: [`app-modules/commerce/SPEC.md`](../../../../app-modules/commerce/SPEC.md); for the "why" [ADR-0006](../../../decisions/0006-commerce-owns-order-state.md), [ADR-0007](../../../decisions/0007-payments-connect-per-organizer.md)
