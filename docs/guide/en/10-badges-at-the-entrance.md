# Badges at the entrance

A visitor's badge has two parts. The first is a **pre-printed A6** with a
lanyard: the same for everyone, made by you outside Konventix. The second is a
**label** with the visitor's own details, printed when they are checked in for
the first time and stuck on the A6. The label printer is a Raspberry Pi with a
Dymo LabelWriter 550 (label 101 × 54 mm). The Pi fetches the labels from
Konventix; Konventix never connects to it. The client for the Pi lives in its own
repository, `konventix/label-station`. Why it is built this way:
[ADR-0098](../../decisions/0098-badges-at-the-entrance.md).

Since 0.43 the A6 is a **two-page PDF you upload** (front and back, the same for
everybody, no personal data), and you decide per brand, event and ticket type who
gets a label and who gets an A6, and how the A6 reaches them: a download, the
printer at the entrance, or a batch print in the console. Why:
[ADR-0105](../../decisions/0105-badges-by-rule-and-an-uploaded-a6.md). The old
console badge with a layout of its own is gone.

- [For visitors](#for-visitors): the label, the preview, Connect
- [For organisers](#for-organisers): the rules, the A6 PDF, stations, lanes, which printer, reprints
- [For the operator](#for-the-operator): the brand's rules and the first steps after the update

## For visitors

### The label

At the entrance you get a printed label for your badge. You choose what it
shows, before you arrive or at any time until you are checked in; there is no
deadline.

1. Open **My tickets** in the account menu and then the ticket (`/my/tickets/…`).
2. In **Your badge label** switch on what you want to show: **Username**,
   **Name**, **Seat**, **Ticket type**, **Social handles**. Choose **Save**.
3. Beside it you see **Preview of your badge label**. It is the same image that
   gets printed.

Good to know:

- Until you choose, the label shows your username, seat and ticket type. Your
  name and social handles stay off; you have to switch them on.
- The label also carries a **QR code to your profile**. It follows the
  **Username** switch: with Username on and a username set, the label has the
  QR code; with Username off, or without a username, it has none. Set a
  username in your profile.
- The QR code on the label does **not** open the door. Your entry code stays on
  your ticket; do not show your ticket on the badge.
- Only the holder of the ticket can choose. Someone who merely bought and
  manages the ticket cannot. If the ticket changes holder, the choices start
  over.
- Crew wear the same badge and the same label. The ticket type shows the role,
  and always does.
- The label is printed when you are first checked in. If you come back in
  later, nothing is printed again. If you lose the badge, the entrance team can
  print the label again.

### The A6 badge

If your organiser gives you an A6, your ticket page says so in one sentence:
whether you get it from the printer at the entrance, from a prepared stack, or
should download it, print it and bring it. Where there is a download,
**Download badge** is on the ticket page, for the holder and for whoever bought
the ticket. The file is the same for everybody; it has nothing personal on it.

If an organiser switched a field to **Always**, it is shown on your ticket page
as on and locked; a field set to **Never** is not shown. Where the organiser
gave your ticket no label, there is no label section.

### Connect

Scan the QR code on someone's badge, or open a profile, and tap **Connect**.
You need to be signed in; if you are not, you are taken to sign in and then back
to the profile.

- Nothing is connected until the other person accepts. They are told in the app
  ("wants to connect") and can switch on mail for these notices in their
  notification settings.
- The other person answers under **My contacts** (account menu): **Accept**,
  **Decline** or **Block**. You see your own requests there too and can
  **Withdraw** one that is still open.
- Once you are connected, **My contacts** lists the person, grouped by the event
  where you met ("Met at …"), with a link to their profile and their
  **social handles** — and they see yours — even if the profile otherwise hides
  them. There are no direct messages.
- **Remove** in **My contacts** ends a connection for both of you. **Block**
  makes the person unable to ask you; they are not told.
- Declined, withdrawn, removed and blocked send nothing to the other person.
  After a decline, they cannot ask again for 30 days, and they are told only
  that it is not possible right now. A person can send 30 requests a day.
- Both of you must be members of the same brand, and you must be allowed to see
  the profile (its visibility setting applies).

## For organisers

You need the permission to manage checkpoints for the stations, lanes and
devices (the **Einlass** role has it), and the permission to print badges for
reprints (also held by **Entrance Staff**). Open the event, then **Entrance**.

### Who gets what: the badge rules

Tab **Badges and labels** (permission to manage badge rules, held by the Entrance
Desk role). For the event, for **Crew** and for **every ticket type of the event**
(also ones not sold yet) you choose whether there is a **label** and whether
there is an **A6 badge**, and for the A6 the routes: **Download**, **Printer at the
entrance**, **Batch print in the console**. **Same as the brand** or **Same as the
event** inherits. The overview at the top shows what applies to each ticket type
and from which level it comes. Everything is read when it is used, so a change
reaches tickets already sold and jobs already waiting.

**Label fields:** **Set the label fields for this event** lets you decide per field
whether it is **Always** on the label, **Visitor's choice** (with a preset) or
**Never**. The profile QR is a field of its own and still needs a username. Crew
always shows its role.

**The A6 PDF:** below the form **Upload PDF**: two A6 pages (105 × 148 mm, upright
or landscape, both turned the same way), the same for everybody. The event's own
PDF goes before the brand's; **Remove PDF** falls back to the brand's. Leave about
103 × 56 mm free on the front for the label. A PDF saved with a very recent
design tool may be refused ("save it again as PDF 1.4"). Off the production
system every copy is marked **TESTSYSTEM**.

**From the console:** on a ticket, **Print A6 badge** prints it even where the
rules give none (a notice says so first, and the print is logged). The attendee
list has **Print missing A6 badges** (every ticket whose rules give the batch route
and that has no A6 yet) and **Print A6 badges for this list** (what the list shows
with its search and filters): one PDF, a copy per ticket, front and back, ready
for a duplex printer, at most 300 at a time. The ticket page lists the **Badges and
labels** issued: what, the way, when, and whether it was a reprint.

**At the entrance:** with the route **Printer at the entrance** the first check-in
also queues an A6 job, but only for a station whose client says it prints A6 (a
client up to version 1.2.0 never does) and only while the visitor has no A6 yet.
The entrance app shows after the scan what to hand over ("A6 from the printer +
label", "Label only", "Nothing to hand out"). A scan carries no ticket type, so
the app shows the crew answer for crew, and for everyone else the answer when it
is the same for all ticket types; a check-in by name shows the type's own.

### Set up a label station

1. Tab **Label stations**, **Add station**.
2. Fill in **Label** (e.g. "Haupteingang, Drucker 1"), **Assigned to** (see the
   next section), **Label rotation** (**90° (Dymo LabelWriter 550)** for the
   printer in question) and, if you want, **Valid until**. **Create station**.
3. A window shows the **Token** and the **Address** for the Raspberry Pi. They
   are shown **once**; copy them into the client's configuration
   (`konventix/label-station`). If you lose the token, revoke the station and add
   a new one.
4. Try it with **Print test label** (More actions on the row). A test label has
   sample data and no ticket.
5. A station that must stop working is **revoked** (More actions); it stops
   at its next request. Labels it has not yet fetched are not printed.

Per station you see when it was last seen, the number of open and failed jobs,
and **Valid until**. A label job that nobody picks up expires after 30 minutes.

### Lanes, scanners and printers

A big entrance often has several lines of scanners side by side. A **lane** is
one of them. Everything here is optional: with no lanes, all labels of a
checkpoint go to the checkpoint's printers.

- Tab **Checkpoints**: on a door checkpoint, **Add lane** (and rename or delete
  it). Deleting a lane deletes neither scanners nor printers; they fall back to
  the checkpoint as a whole. A checkpoint that still has a label station cannot
  be deleted; move or revoke the station first.
- Tab **Devices**: each scanner has a **Lane** you can choose (from the lanes of
  its checkpoint).
- Tab **Label stations**: **Assigned to** has three kinds of answer: **Whole
  event**; a checkpoint for **all lanes**; or a checkpoint → lane. You can change
  it on the row.

### Which printer gets a label

When someone is checked in for the first time, one label job is made. The
scanner they were scanned at decides where it goes:

1. A printer on **the scanner's lane**, if the lane has one.
2. If it has none: a printer for **all lanes of that checkpoint**.
3. If there is none either: a printer on any lane of that checkpoint (this is
   also what a check-in at a scanner without a lane gets).
4. If the checkpoint has no printer at all: a printer for the **whole event**.
5. If there is none, no label is printed. You can still reprint.

A check-in at the **console desk** has no door. It goes to a printer for the
**whole event** first; if the event has none, to any printer of the event that
has "Print on check-in" on, with the same choice among them (online and least
busy, else it waits). A printer with the switch off is never chosen.

A check-in that is **undone** at the door before its label was fetched voids
that label. When the person is checked in again, the label is made then. A label
that was already fetched or printed stays.

Within one of these steps, the printer that is **online** (it has asked for work
in the last minute) and has the fewest labels waiting gets it; on a tie, the
one that was added first. If none of them is online, the label waits at the
least busy one until it is back.

Two rules to know:

- **A label does not move on to the next step when its printer is down.** A
  printer for the whole event may stand at the info point, and a label that
  turns up there is worse than one that waits at the door. The one exception: if
  the printers of the scanner's lane are all offline, an online printer for all
  lanes of the same checkpoint takes the label. Another lane's printer never
  does.
- If you want a lane's labels to be picked up when its printer fails, put a
  second printer on **all lanes** of that checkpoint.

### Print on check-in

The switch **Print on check-in** (tab **Label stations**, on by default) is per
station. Switched off, the station prints only test labels and reprints. If all
printers that could take a label are switched off, nothing is printed at that
checkpoint — switching off decides; it does not pass the label on.

### Reprints

When a badge is lost or a print failed:

- On the ticket page in the console, **Reprint label**, choose a **Label
  station** and **Print label**.
- In the **Attendees** list, the row action **Reprint label** does the same for
  issued and assigned tickets. It appears when the event has a usable station.

A reprint goes to the station you choose, not by the rules above. The label shows
what the holder has chosen at that moment. A reprint is marked as one in the
badge history once the station has printed it.

### The "Printer" column and its warnings

The tab **Label stations** has a **Printer** column. It shows whether the
printer is **Ready**, **Printing**, **Stopped** or **Unknown**, with the client
version and the time of its last report. **Unknown** means the client never
reported, as with an older client. A red warning appears on a station that has
labels waiting while the printer is **Stopped** ("Check the paper and the
printer's status light") or while the station has not been seen for three
minutes ("Check the Raspberry Pi and the network"). The operator's monitoring
alerts on the same condition.

### The label stations tab warns

If the rules give no ticket of the event a label, the tab **Label stations** says
so at the top: the stations then print nothing at check-in.

### Designing the pre-printed A6

Konventix provides **no template** for the A6; you design it outside Konventix,
then either upload it (see the badge rules above) or print it yourself and hand
it out. Two things to plan for:

- **A free area of about 103 × 56 mm** on the front. The label (101 × 54 mm)
  sticks across the A6, which is 105 mm wide, with roughly 2 mm to spare on each
  side.
- **The back** is yours: event information and the published agenda. The label
  sticks on the front only.

Everyone, crew included, gets the same A6. Do not print an entry code on it:
the badge is worn in the open.

Note that the LabelWriter 550 only accepts genuine Dymo labels (it reads a chip
in the roll).

## For the operator

- **Brand page, card Badges and labels:** the brand's rules (only the operator
  can save them), the crew's own answer, the label fields and the A6 with its
  routes, and the A6 PDF. Until you save them, **nothing changes**: every holder
  gets a label as before, and there is no A6.
- The deployment setting `ADMISSION_BADGES_WITHOUT_RULES` (`today`, the default,
  or `off`) decides what a brand without saved rules does. With `off`, nobody
  gets a label or an A6 until the brand's rules are saved. Save the brand's
  rules **before** you switch it to `off`; see
  [`docs/operations.md`](../../operations.md) (Badges and labels).

## Further reading

- [Admission](modules/admission.md), [Community](modules/community.md)
- For the operator: [`docs/operations.md`](../../operations.md) (Label stations)
- For developers: [ADR-0098](../../decisions/0098-badges-at-the-entrance.md)
