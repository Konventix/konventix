# Event (event)

An event is the date everything else builds up to: a name, a time span, a place and a life cycle from "Draft" to "Archived". Registrations, tickets, seating plan, tournaments and shifts all hang off an event. This module maintains the event itself, its venues and the public pages for both.

**Always on** — part of every brand's core and cannot be switched off (see [Setting up a brand](../03-setting-up-a-brand.md#modules)).

## Who works with it

- **Brand Admin** creates and edits events and venues, publishes, calls off and archives. The module ships no default role of its own; for fewer rights you need a custom role ([Roles and users](../06-roles-and-users.md)).
- **Visitors** see the public list, the event page and the venue page, and add the date to their calendar.

## Where to find it

- **Event › Events** (`/admin/events`): the list. Clicking a name opens the **Dashboard** with the status buttons and the areas **Edit**, **Live hub**, **Attendees**, **Entrance**, **Cash desk** and, depending on the modules switched on, **Programme**, **Staffing**, **Sponsors**, **Shoutbox**.
- **Event › Venues** (`/admin/venues`).
- Public: **Events** in the brand menu (`/events`, split into **Upcoming** and **Past**), `/events/<slug>` and `/venues/<slug>`.
- Two blocks for pages: **Event hero** and **Countdown** ([Platform](platform.md)).

## Key terms

- **State** — Draft, Announced, Published, Running, Concluded, Archived, Called off.
- **Slug** — the name in the address, e.g. `demo-lan-vorverkauf`; **Legacy slug (redirect)** redirects links from a former system.
- **Visibility** — **Public** (shown in the list) or **Unlisted** (reachable by link only, in any state, drafts included).
- **Days** — the individual event days; **Day ends at** keeps the live hub open past midnight.
- **Re-entry policy** — how often a ticket is accepted: **Unlimited**, **Once per day** or **Once only**.
- **Live hub** — the page for admitted guests during the event (`/live`); you set its cards and their order here.

## Everyday tasks

**Create and publish an event**

1. **New event**: enter brand, **Name**, **Slug**, start (**Starts on**, **Starts at**), end (**Ends on**, **Ends at**) and **Timezone**, then **Create**.
2. On the edit page set **Description**, **Banner** and **Ticket image**, enter every event day under **Days** (**Add day**) and attach a place under **Venues** with **Assign**. **Save changes**.
3. On the dashboard click **Publish**; to tease it first, **Announce**.

**Guide the event through its life**

At the start **Start**, afterwards **Conclude**, later **Archive**. The dashboard only shows the buttons that are possible in the current state and that your role allows. Every change first opens a dialog that names the event, its date and what will happen; the focus starts on **Cancel**, so a stray Enter or a second click triggers nothing. For **Conclude**, **Cancel event** and **Archive** you also have to type the event's name (case and surrounding spaces do not matter); **Cancel event** asks for its reason code there. When you press **Start** and the event begins more than a day from now, the dialog warns you with the date on the event's own clock ("starts on November 20, in 15 days"); the warning does not stop you from starting early on purpose. No change sends a mail.

A start made by mistake can be taken back with **Undo start** (shown while **Running**): the event is **Published** again and check-ins already recorded stay. **Conclude**, **Cancel event** and **Archive** cannot be undone.

**Maintain a venue**

**New venue**, then **Edit**: address, **Coordinates** of the building and the entrance (so **Open in maps** works), **Access notes**, **Parking spots**, **Loading zones**, **Opening times**, **Images**. The venue's public page is reachable as long as at least one assigned event is publicly reachable.

## Good to know

- A draft is not publicly reachable (except **Unlisted**). **Unpublish** leads to **Announced**, not back to Draft.
- **Conclude** is offered for **Running**; an event that has already ended without ever being started can also be concluded from **Announced** or **Published** in one step.
- Called-off events stay in the list with the **Called off** notice and do not become active again; **Archive** puts them away like a concluded event. Calling off neither ends sales nor refunds money: you maintain sales windows and orders yourself ([Registration](registration.md), [Commerce](commerce.md)).
- Once an event is concluded, archived or called off, buyers can no longer hand over tickets or change seats; the team can still correct ([Admission](admission.md)).
- Times are local time in the event's **Timezone**. Check-in only works on days listed under **Days**.
- The **Event hero** shows the share of taken seats with **Show capacity bar**; without a seat limit, or for a non-public event, nothing appears.

## Try it on the demo brand

- Open **Event › Events**: every phase has its own event, from **Demo-LAN Planung** (draft, unlisted) via **Demo-LAN Ankündigung** and **Demo-LAN Vorverkauf** to **Demo-LAN Live** (running; its name carries the date of the seed), **Demo-LAN Rückblick** (concluded), **Demo-LAN Archiv** and **Demo-Turniertag (abgesagt)**. Each description says what to look at there. At the called-off tournament day you see the note **Called off** and can **Archive** the event.
- Open **Venues › Demo-Halle** (Stralsund): coordinates, access notes, parking spots, loading zones and opening times; on the public page **Open in maps** leads to the hall. The second venue is the **Demo-Turnhalle** (Greifswald) of the tournament day.
- As Anna Demo ([Identity](identity.md)) you see the live hub during **Demo-LAN Live**; you set up its layout under the event's **Live hub**. At **Demo-LAN Rückblick** the **Re-entry policy** is **Once per day**.

## Further reading

- [Platform](platform.md) (pages and blocks), [Registration](registration.md), [Admission](admission.md)
- [Core concepts](../01-core-concepts.md), [Roles and users](../06-roles-and-users.md)
- For developers: [`app-modules/event/SPEC.md`](../../../../app-modules/event/SPEC.md); for the "why" of the lock after an event ends [ADR-0092](../../../decisions/0092-tickets-of-a-closed-event-are-locked-for-self-service.md)
