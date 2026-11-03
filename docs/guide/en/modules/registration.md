# Registration (registration)

Registration governs who may sign up for an event and under which conditions: as a guest, crew member, sponsor or exhibitor. A registration is a contract with a status, not yet the ticket itself; confirmed registrations produce the tickets ([Admission](admission.md)). The module also decides how many places there are and who goes on the waitlist.

**Always on** — part of every brand's core and cannot be switched off (see [Setting up a brand](../03-setting-up-a-brand.md#modules)).

## Who works with it

- **Brand Admin** creates registration types, entry conditions and quotas and may also reduce registrations.
- **Registration Desk** sees registrations, approves them, checks declarations and exports; the role does not edit registration types.
- **Guests** register (they need an account for it), see **My registrations** and accept waitlist offers.

## Where to find it

- **Registration › Registrations**, **Registration types**, **Entry conditions**, **Quotas**.
- Public: the offer is on the event page (`/events/<slug>`), plus **Who’s coming** (`/events/<slug>/attendees`) if the event allows the list; for guests **My registrations** in the account menu.
- Blocks for pages: **Ticket sales** and **Tickets for event**.

## Key terms

- **Registration type** — the offer, e.g. "Sitzplatz" or "Crew", described by **Visibility** (**Public**, **Link only**, **Invite only**), **Approval**, **Settlement** (**Free of charge**, **Requires payment**, **External**) and **Confirmation gate** (**On submit**, **On approval**, **On payment**).
- **Quota** — a shared pool of places that one or more registration types draw on (**Capacity**, **Taken**, **Left**).
- **Grants** — what a confirmed registration entitles to: **Admission**, **Seating** or **Resource claim**. A **row ticket** is a registration type with a seating grant that books a whole row ([Resources](resources.md)).
- **Entry condition** — a sentence registrants confirm as a required checkbox, e.g. about minimum age. Depending on **Verification** the door also asks for a document.
- **Waitlist** — when a quota is empty, registrations queue; when a place frees up, the next person gets an offer that is valid for 48 hours.

## Everyday tasks

**Create a registration type**

1. **Registration › Registration types › New type**: choose event, name and the axes, **Create**.
2. On the type's page set **Price** (**Net amount**, **Tax class**), **Payment methods**, **Sales window** (**Sale starts**, **Sale ends**), **Grants** and **Quotas**, **Save**.

**Work through registrations**

**Registration › Registrations**: filter by **Status**, select rows, then **Approve** with the number of rows at the top. **CSV** exports the filtered list. The row action **Reduce** takes units back (the money returns by credit note).

**Check a declaration**

Open the registration; under **Entry conditions** you set **Verify**, **Refuse** or **Waive**.

## Good to know

- As soon as someone has registered under a type, its terms are frozen: only name, visibility, quotas and the list of entry conditions stay editable, anything else needs a new type.
- Sales follow the type's **Sales window**, not the event's state. After **Sale ends** the type disappears from the event page.
- Types with **Link only** or **Invite only** do not appear on the event page.
- "Entry condition" here means the declaration for reduced or age-restricted tickets. Terms and privacy are **Policies** ([Compliance](compliance.md)).
- **Checked by the operator** blocks nothing; a blocking check is **Approval required**.
- A row ticket can neither be reduced nor amended, only cancelled whole.
- A type can have its own payment methods and its own **Default payment method** ([Payments](../05-payments.md)).

## Try it on the demo brand

- Open the **Registration types** of **Demo-LAN Vorverkauf**: **Early Bird** (sale ended), **Sitzplatz**, **10er Reihe** (row ticket with ten tickets), **Besuch** (free), **Crew** (with approval), **Sponsor** (invite only, invoice) and **Late Bird** (sale not started yet). Each type draws on a **Quota**: **Sitzplätze**, **10er Reihen**, **Tagesbesuch**, **Crew**, **Sponsoren** or **Turnierplätze**. One **Entry condition** asks you to confirm the minimum age (16).
- Under **Registrations** you find crew registrations waiting for your approval, next to approved ones and a refused one.
- At **Demo-LAN Live** the quota **Tagesbesuch** is sold out; an offer is waiting on the waitlist and is valid for 48 hours from the seed.
- As Anna or David, **My registrations** shows what the guest side looks like; as Frieda you can walk through a registration yourself ([Demo brand and test instance](../08-demo-brand-and-test-instance.md)).
- The **Event hero** on the home page shows the capacity bar for **Demo-LAN Vorverkauf**. At **Demo-LAN Ankündigung** the registration types are visible but not yet on sale.

## Further reading

- [Event](event.md), [Commerce](commerce.md), [Admission](admission.md), [Resources](resources.md)
- [Abandoned checkouts](abandoned-checkouts.md): what happens to never-paid registrations from the cart
- [Payments](../05-payments.md), [Roles and users](../06-roles-and-users.md)
- For developers: [`app-modules/registration/SPEC.md`](../../../../app-modules/registration/SPEC.md); for the "why" of the axes [ADR-0005](../../../decisions/0005-registration-admission-separation.md), of row tickets [ADR-0090](../../../decisions/0090-row-tickets-book-a-whole-row.md), of payment methods [ADR-0091](../../../decisions/0091-payment-methods-per-ticket-type.md)
