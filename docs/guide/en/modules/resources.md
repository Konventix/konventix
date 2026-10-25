# Resources (resources)

Resources manages everything an event has only a limited amount of and that somebody can claim for themselves. Today that means the hall's seating plan, the attendees' seat choice and row tickets for whole groups. You also draw the hall's stations (check-in, infopoint, tournament desk, coffee bar, pickup point) into the plan here.

**Switchable per brand** (module switch, see [Setting up a brand](../03-setting-up-a-brand.md#modules)). With the module off, the brand keeps selling registrations but allocates no seats.

## Who works with it

- **Planner** creates categories and draws and publishes seating plans. **Resource Desk** sees plans and occupancy, moves people and releases seats, but does not draw plans. **Brand Admin** may do both ([Roles and users](../06-roles-and-users.md)).
- Attendees choose their own seat when their registration type allows it. Guests see the public seating plan.

## Where to find it

- Console: **Resources › Categories**, **Resources › Seating plans**, **Resources › Plan view**.
- On an event's overview page the **Seats** card shows how many seats are **Booked**, **Held** and **Free**. **Open the plan view** and "… without a seat" lead on; the second opens **Without a seat**.
- Attendees: **My registrations** and **My tickets** (**Choose a seat**, **Change seat**).
- Public: any page with the **Public seat plan** block (**Content › Pages**).

## Key terms

- **Category**: a kind of seat with a colour and a symbol (e.g. standard seat). Every seat needs one; categories belong to one event.
- **Seating plan**: an event's hall plan. It stays a **Draft** until you click **Publish**.
- **Seating mode**: **pick** (attendees choose themselves) or **assign** (the organisers allocate). You set it on the registration type.
- **Row ticket**: books a whole, empty **Row**; the group spreads out inside it.

## Everyday tasks

1. **Build a seating plan:** Under **Categories** create at least one with **New category**. Then create the hall plan under **Seating plans** with **New plan** (event, venue, size in millimetres). In the editor **Add group** places a row or a grid; stations and labels can be added where needed. **Check**, **Save**, **Publish**. A finished plan file is loaded with **Import**.
2. **Move someone:** On **Without a seat** you give out seats by clicking in the plan or with **Assign seat** in the table. For an existing registration use the **Seat assignment** card (**Move seat**, **Release seat**). For the organisation, reserve in the editor: click the seat, **Reserve for the organisation**.
3. **Look after row tickets:** Once row tickets exist, **Without a seat** has more tabs: **Row tickets** shows every booked row, **Row tickets without a seat** the tickets without a chosen seat, **Open row tickets** the rows waiting for approval or payment. You can step in with **Change seats**, **Swap seats** and **Move row**.
4. **Show the plan:** In the **Plan view** you pick a **Viewpoint** (every station is one), save sections with **Save this view** and show a name, team or tournament status with **Show on seats**. The **Beamer and print view** is for the projector.

## Good to know

- Only published plans reach the seat choice, the plan view and the public block. The block shows only plans of publicly listed events.
- If a save changes occupied seats, **Occupied places affected** opens. Releasing sends those people back to choosing a seat, without a mail. A booked row cannot be changed: move the row ticket first.
- Blocked seats, or seats reserved for the organisation, use up the linked quota like a sale.
- Names appear on the public seating plan only if the event allows **Names on the public seating plan** **and** the person ticked **Show my username on the seating plan**; only the username is shown.
- Once an event is concluded (**Conclude**), archived or called off, buyers and holders can no longer change seats, row or group name ("This event is over, so its seats can no longer change."). The organisers may still correct. The status counts, not the date.
- Pickup in the shop needs exactly one active, published **Pickup point** on the plan. Entrance checkpoints bind to stations of the published plan.

## Try it on the demo brand

- On **Demo-LAN Vorverkauf** open the **Plan view** of the **Saalplan** (Demo-Halle, 32 × 24 m, 176 places): blocks A to H as rows (**Reihe A1** to **Reihe H2**, B and C form the **Clan-Bereich** for row tickets only), twelve single seats (four accessible), the **Orga-Tisch** with four places reserved for the organisation, a blocked island G, stage, tables, pillars and signs, and the stations Einlass, Infopoint, Turnierleitung, Kaffeebar and Abholung. Try **Viewpoint**, **Saved views** (four exist) and **Show on seats**. About 60 % of the single tickets have a seat picked already; accessible seats are taken too. In the editor (**Resources › Seating plans**) you see the "Orga-Tisch" reserved.
- **Without a seat › Row tickets** shows **Ben Demo**'s row (**Reihe B1**) with its group name **Bens Clan** and tickets not handed out yet; at **Demo-LAN Live** his row is **Reihe C1**.
- As **Anna Demo** you see under **My tickets** what the seat choice looks like. The **Sitzplan** menu entry of the demo brand shows the public plan of the presale.
- **Demo-Turniertag (abgesagt)** carries the published Saalplan of the Demo-Halle too, although it took place in the Demo-Turnhalle and sells no seats.
- **Demo-LAN Rückblick** is concluded: its seats are locked. **Demo-LAN Planung** has an unpublished copy of the plan, visible only in the console; it is good for practising **Check** and **Publish**.

## Further reading

- [Registration (registration)](registration.md): registration types, seating mode, row tickets, quotas
- [Admission (admission)](admission.md): checkpoints at stations, the seat display at check-in
- [Competition (competition)](competition.md): tournament status on the seats
- For developers: [`app-modules/resources/SPEC.md`](../../../../app-modules/resources/SPEC.md)
- Why it is like this: [ADR-0060](../../../decisions/0060-seating-lives-in-resources.md) (seating lives in Resources), [ADR-0090](../../../decisions/0090-row-tickets-book-a-whole-row.md) (row tickets), [ADR-0092](../../../decisions/0092-tickets-of-a-closed-event-are-locked-for-self-service.md) (lock after an event closes)
