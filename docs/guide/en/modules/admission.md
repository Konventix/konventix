# Admission (admission)

Admission governs who may be on site. Every confirmed registration produces one or more tickets, one per person: a right of entry with holder, validity, QR code and check-in history. The module takes care of handing tickets on, check-in at the entrance, the attendee list and badges.

**Always on** — part of every brand's core and cannot be switched off (see [Setting up a brand](../03-setting-up-a-brand.md#modules)).

## Who works with it

- **Entrance Desk**: attendee list, manual check-in, checkpoints, devices, log.
- **Entrance Staff**: view the log, print badges, assign tickets.
- **Brand Admin**: all of it.
- **Buyers** manage their tickets and hand them on, **holders** download their ticket. The devices' door app needs no user account.

## Where to find it

- On an event's dashboard ([Event](event.md)): **Entrance** with the tabs **Check-in**, **Checkpoints**, **Door checks**, **Devices** and **Log**, plus **Attendees**.
- The devices' door app runs at `/entrance` on the brand address.
- For guests: **My tickets** in the account menu (`/my/tickets`). Every ticket has a page with QR code and seat, plus **Download PDF**; handing a ticket on goes through the registration under **My registrations**.

## Key terms

- **Ticket** — one person's right of entry; states include **Unassigned** and **Revoked**.
- **Buyer** and **Holder** — who bought and who holds the ticket. The buyer manages the tickets of a registration.
- **Checkpoint** — an entrance where devices check people in, optionally tied to a **Station** on the hall plan.
- **Device** — a scanner or tablet, signed in with a pairing code.
- **Door check** — a question asked of every guest, e.g. "Wristband handed out"; a check answered as not done is recorded, the guest still gets in.
- **Re-entry policy** — the event's rule for how often a ticket is accepted ([Event](event.md)).

## Everyday tasks

**Hand a ticket on (buyer)**

1. **My registrations**, open the registration. For each ticket: **This one is mine**, or **Invite** by email (**Send invitation**) or **Create a link to copy**.
   You can also do this from **My tickets**: under **Tickets you manage**, **Assign** opens the ticket, and a ticket nobody holds yet offers the same two choices right there. Once the event is over, no action is offered.
2. The invited person opens the link and chooses **Claim this ticket**. **Withdraw** takes an invitation back, **Take back** the ticket itself, as long as the door has not accepted it.

**Set up the entrance**

Open **Entrance** on the event's dashboard.

1. Tab **Checkpoints**, **Add checkpoint**, with a **Station** if needed.
2. Tab **Devices**, **Add device**: **Label**, **Checkpoint**, **Valid until**, **Create device**. You scan the pairing code with the tablet; it is shown only once.
3. In the tab **Door checks** you set questions for all guests.

**Lock the door app with a PIN**

A device can have a PIN lock for its door app, for tablets that sit unattended or pass through many hands.

1. In **Entrance**, tab **Devices**, open the row's menu and choose **PIN lock…**.
2. Enter a **PIN** of 4 to 8 digits and choose the idle time (**Never**, 1, 5 or 15 minutes, 5 by default). **Save**. Without a PIN the device has no lock at all.
3. On the tablet a **Lock door** button appears on the scan screen, and the door locks by itself when nobody touches, types or scans for the idle time. A locked door shows only the PIN pad: no camera, no search, no scanner input. The door keeps syncing, so queued scans still upload.

- **Everyone who works that door needs the PIN.** There is one PIN per device, not per person.
- After 5 wrong tries the pad waits 30 seconds. The lock stays on after a reload or a restart of the browser.
- **Forgotten PIN:** set a new one or choose **Remove PIN** in the same dialog. The door picks it up the next time it syncs; a removed PIN unlocks the door by itself. A tablet without a connection keeps the old PIN until then.
- The tablet checks the PIN itself, also offline. That keeps accidents and casual misuse away, but it is **not strong security**: someone who is determined and holds the tablet can get past it. It also cannot stop anyone from leaving the browser; use the tablet's own screen pinning for that.
- The PIN lock needs the door app to be opened over HTTPS (as in normal operation). On a page that is not secure it cannot check the PIN, so the door works unlocked and says so on the scan screen.

**Check in by hand**

In **Entrance** the tab **Check-in**: scan a ticket or search by name, email or ticket reference. The same works in the **Attendees** list with **Check in** and **Check out**; **Export CSV** and **Print list** are there too.

**Badges, labels and lanes**

The label printed at first check-in, label stations, lanes and reprints are described in [Badges at the entrance](../10-badges-at-the-entrance.md). Tabs **Label stations** and, in **Checkpoints**, the lanes belong to **Entrance**; a ticket's page has **Your badge label** for the holder.

## Good to know

- The door asks whether a ticket is valid, never whether it is paid.
- Check-in only works on days listed in the event under **Days**.
- Once the event is concluded, archived or called off, buyers can no longer assign, invite, take back or claim tickets or change a seat; they see **Event is over**. The team can still correct.
- A ticket can be locked (**Ticket locked**), for example because of a tournament entry; while it is, the holder cannot change.
- **Revoke** locks a device out at once; scans not yet synced are lost.
- A checkpoint can only be deleted while no device and no check-in belongs to it. If it sits at a pickup point, **Hand over pickups here** lets it hand out pre-orders ([Commerce](commerce.md)).
- If a ticket has no account as holder, the live hub opens for nobody.

## Try it on the demo brand

- At **Demo-LAN Live** (running) open **Entrance**: 73 registrations with 97 tickets, about 80 % of them admitted, the rest still outside. The **Checkpoints** (Haupteingang, Infopoint, Abholung, Crew-Eingang) are tied to stations on the hall plan; the tablets under **Devices** are paired, one is revoked, and a **Door check** asks about the wristband at first entry. In **Log** and **Attendees** you see the scans of yesterday and today, check-outs, an undone scan, three unreadable codes and check-ins at the console. Anna is checked in; her Vorverkauf ticket was refused here as a ticket for another event.
- Sign in as Hanna: at **Demo-LAN Live** she has an accepted scanner shift in team Einlass, the tablets are paired in her name, and she sees only what the door needs.
- At **Demo-LAN Vorverkauf** Ben holds a row ticket; under **My registrations** he sees his ten tickets: six are named, two have open invitations (one by mail, one by link; they expire seven days after the seed), two have no name yet. The history shows a take-back and a change of holder. Here a **Door check** asks about the bag control at every entrance.
- At **Demo-LAN Rückblick** (concluded) the door history shows a refused re-entry (rule **Once per day**), and you see the lock: tickets can no longer be handed on. **Demo-LAN Archiv** has a door history too.

## Further reading

- [Registration](registration.md), [Event](event.md), [Resources](resources.md) (the seat on a ticket)
- [Roles and users](../06-roles-and-users.md)
- For developers: [`app-modules/admission/SPEC.md`](../../../../app-modules/admission/SPEC.md); for the "why" [ADR-0085](../../../decisions/0085-ticket-lock-and-ticket-holding.md), [ADR-0092](../../../decisions/0092-tickets-of-a-closed-event-are-locked-for-self-service.md)
