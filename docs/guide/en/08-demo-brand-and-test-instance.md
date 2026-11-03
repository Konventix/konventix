# Demo brand and test instance

The brand **Konventix Demo** runs on Konventix's test instance. It is meant for organisers who want to get to know Konventix and practise before their next event. This page tells you how to get in, what you find there and where to start.

## What it is for

The demo brand shows every module in use. For each [module introduction](modules/README.md) there is a screen with data that looks real: one event per phase, from draft to archive, plus demo accounts for guests, helpers and the entrance.

You may click, change and delete anything there. None of it is real: names, places, orders and photos are made up, and no money moves, because payments run with Stripe test cards. Never enter real payment details.

## Access

- **Addresses:** the brand pages live at `https://demo.staging.sxlan.de`, the admin console at `https://admin.staging.sxlan.de/admin`.
- **Your account:** in the console you work with your own account, not with a demo account. If you do not have one yet, create it on the brand site with **Sign up** if the operator has registration open ([First start](02-first-start.md#operator-settings)), or ask the operator. Pick the brand **Konventix Demo** at the top of the console.
- **Your role:** an Operator Admin grants the role **Brand Admin** on the demo brand under **Identity › Roles**; some of you also get **Operator Admin** ([Roles and users](06-roles-and-users.md#granting-roles)). If a menu entry a page mentions is missing, the role is almost always the reason.
- **What Brand Admin may do:** everything that can be granted to a brand: events, registration types, orders, seating plan, staffing, tournaments, content and support. This does **not** include granting roles, switching modules, host names, payment providers (**Settlement**), data requests, the audit trail, API tokens and the operator settings ([What stays with the operator](06-roles-and-users.md#what-stays-with-the-operator)). Whoever wants to practise those needs **Operator Admin**.
- **The demo accounts:** `<name>@demo.konventix.invalid`, user name `demo-<name>` (so `demo-anna`), all with the same password. It is printed once when the demo data is first seeded; ask whoever seeded it. Use a private browser window to sign in as a demo account, so your own account stays signed in beside it.
- **Mail:** the addresses `@demo.konventix.invalid` can never receive mail. A mail to them appears in the delivery log (**Messaging › Messages**) as **Skipped**; the demo accounts never get real post. Mail to real addresses, yours for instance, does not reach real mailboxes but lands in a Mailpit test inbox of the instance; ask the operator for access ([Messaging](modules/messaging.md), [Mail](04-mail.md)).

## The events

There are seven events. Their dates are relative to the day the demo data was seeded. Each description says what to look at there.

| Event | Phase | What there is to see | Try this |
| --- | --- | --- | --- |
| **Demo-LAN Vorverkauf** | published, sales open | The practice event: seven registration types (**Early Bird** ended, **Sitzplatz**, **10er Reihe**, **Besuch**, **Crew**, **Sponsor** invite only, **Late Bird** not yet on sale), quotas with a capacity bar, three coupons, orders in every state, a seating plan with island G blocked and the Orga-Tisch reserved, shifts, CS2 pre-signup, programme, news, support requests | Buy as Frieda, Emil's transfer, Ben's row, shifts |
| **Demo-LAN Live** (with the seed's date) | running | A three-day weekend that began yesterday at 10:00 and ends tomorrow at 18:00: 73 registrations with 97 tickets, about 80 % already admitted, the CS2 bracket half played, Rocket League with a dispute and a call to play, a leaderboard, a programme with "Now / Up next", shoutbox, an urgent announcement, pickups and cash desk, a waitlist offer | Check in, report a result, settle a dispute |
| **Demo-LAN Rückblick** | concluded | Door history (one refused re-entry), finished tournaments with standings next to the prize list, a public gallery in the **Photos** section, an after-show post, sponsors, the roster as history, tickets and seats locked | As Anna open **My tickets**: **Event is over** |
| **Demo-LAN Archiv** | archived | A small history: registrations, door history, a finished tournament, a members-only gallery, archived news | Compare the gallery as guest and as Anna; approve the waiting comment |
| **Demo-LAN Ankündigung** | announced | A teaser post, ticket types visible but not on sale, a published seating plan; neither staffing nor tournament interest | Set a sales window and see what guests notice |
| **Demo-LAN Planung** | draft, unlisted | Draft registration types, an unpublished copy of the seating plan, teams without shifts, a draft programme; visible in the console only | The safe practice ground: create registration types, publish the plan |
| **Demo-Turniertag (abgesagt)** | called off | 20 registrations and 12 paid orders, 11 of them refunded, one still paid; a cancellation message to the registered people, a called-off tournament and called-off shifts, the venue **Demo-Turnhalle** (the seating plan is nevertheless the published Saalplan of the Demo-Halle) | Follow the course of a cancellation |

## The personas

The seven demo accounts each show one point of view. Guests and players sign in on the brand site `https://demo.staging.sxlan.de`; Clara and Hanna work in the console under `/admin` on the admin host.

| Persona | Shows | Sign in and open |
| --- | --- | --- |
| **Anna Demo** | A guest with her own seat at **Demo-LAN Live** (checked in, seat picked) and **Demo-LAN Vorverkauf**; a public profile, named on the seating plan; one resolved support request, a fulfilled data export, notices in the inbox. Her Vorverkauf ticket was refused at the **Live** door as a ticket for another event | **My tickets**, **My support requests**, the bell, the live hub `/live` |
| **Ben Demo** | Clan captain with a **10er Reihe** (10 tickets) at **Vorverkauf** on row B1 and at **Live** on row C1, row group **Bens Clan**: Ben and five members are named, two invitations are open (one by mail, one by link; they expire seven days after the seed), two tickets have no name yet; team **Bens Clan** in the tournament | **My registrations** at **Demo-LAN Vorverkauf** |
| **Clara Demo** | Helper (role **Helper**): at **Live** on an Infopoint shift that is running at seed time; at **Vorverkauf** she took one shift and gave one back | **Staffing** |
| **David Demo** | Player with his own seat at **Live** and **Vorverkauf**, captain of **Team David** in the CS2 tournament at **Live**: his quarter-final has the other side's report and waits for his; also the CS2 cup pre-signup at **Vorverkauf**, mail switched off and a support request about a result report | **My tournaments** |
| **Emil Demo** | Buyer: an **Early Bird** on invoice, overdue and dunned, and a **Sitzplatz** with an open bank transfer; a support request about the transfer, a refused data export | **My orders** |
| **Frieda Demo** | A fresh account without tickets, profile visible to the event's attendees only; meant for a purchase with the Stripe test card | the event page of **Demo-LAN Vorverkauf** |
| **Hanna Demo** | Entrance (role **Entrance Staff**): an accepted scanner shift in team Einlass at **Live**, tablets paired in her name | the console: she sees only what the entrance needs |

Other roles sit with members you cannot sign in as, such as support handling, crew lead and editorial. You see their work in the lists.

## Exercises

The exercises follow an event from preparation to the day itself. Each points to the module page that explains the topic.

1. **Create a registration type with a sales window and payment methods** ([Registration](modules/registration.md)). Practise on **Demo-LAN Planung**: **Registration › Registration types › New type**, choose event and name, **Create**. On the type's page set the **Price** (**Net amount**, **Tax class**), the **Payment methods** ([Payments](05-payments.md)) and the **Sales window** (**Sale starts**, **Sale ends**), then **Save**.
2. **Buy as Frieda with a Stripe test card** ([Commerce](modules/commerce.md)). Open **Events › Demo-LAN Vorverkauf**, choose **Register** on **Sitzplatz** and confirm the age condition (16+). In the cart redeem the discount code `DEMO10` with **Apply**, choose **Card, Apple Pay, Google Pay** and pay with `4242 4242 4242 4242`, any future date and any CVC. The order then appears under **My orders**, the ticket under **My tickets**, and in the console under **Commerce › Orders** it is paid.
3. **Book Emil's bank transfer** ([Commerce](modules/commerce.md)). **Commerce › Orders**, section **Awaiting settlement**, open Emil's **Sitzplatz** order, **Book payment**. His overdue invoice shows you what **Send reminder** and **Extend deadline** look like.
4. **Look after Ben's row** ([Admission](modules/admission.md), [Resources](modules/resources.md)). As Ben open the two nameless tickets under **My registrations** at **Demo-LAN Vorverkauf** and hand one on with **Invite** and **Create a link to copy** (mail to demo addresses does not arrive). In the console open **Without a seat** from the event's dashboard and there the tab **Row tickets**; it shows the row, and **Move row** lets you try an intervention.
5. **Choose a seat** ([Resources](modules/resources.md)). As Frieda after exercise 2: **My tickets**, **Choose a seat**. The blocked island G and the Orga-Tisch cannot be picked. Change the seat with **Change seat** and check the console's **Plan view**.
6. **Publish the seating plan** ([Resources](modules/resources.md)). **Resources › Seating plans**, open the unpublished plan of **Demo-LAN Planung**, **Check**, **Save**, **Publish**. Only then does it reach seat choice and the plan view.
7. **Check someone in at the door** ([Admission](modules/admission.md)). At **Demo-LAN Live** in **Entrance**, tab **Check-in**, look for a person who is still outside and check them in; the **Log** holds the scans, refused codes included. In **Attendees**, **Check in** and **Check out** work the same way.
8. **Run a shift change** ([Staffing](modules/staffing.md)). As Clara take an open shift in the roster of **Demo-LAN Vorverkauf** with **Take this** and hand another back with **Give back**. As Brand Admin **Gaps only** shows where someone is missing; fill the gap with **Assign** and take a person off with **Release from shift**.
9. **Record a result and settle the dispute** ([Competition](modules/competition.md)). As David report the result of his quarter-final under **My tournaments**. In the console open **Competition › Competitions**, at **Demo-LAN Live** the competition **Rocket League 2on2**, on its desk (**Tournament desk**) the dispute, and decide it with a reason. The **Competition board** shows pauses and the **Call to play**.
10. **Publish a news post for a set time** ([Content](modules/content.md)). **Content › Content › New entry**, type **News**, title, **Create**, write the text and tick **Allow comments**. Enter a time two minutes from now under **Publish at (leave empty for now)** and click **Schedule publication**. The post then appears under **News**; reported comments land under **Platform › Moderation**.
11. **Answer a support request** ([Support](modules/support.md)). All requests from the demo data have been seen already; you only see the state **Received** on one of your own. As Frieda send a report through **Feedback** (not with **Purchase affected**). In the console open it under **Support › Support requests**, click **Assign to me**, answer through **Who reads this** with **Reply to the reporter** and **Add to thread**, and set it to **Resolved**. Frieda reads the answer under **My support requests**.
12. **Conclude an event and see the lock** ([Event](modules/event.md), [Admission](modules/admission.md)). Under **Event › Events › New event** create an event of your own with a free registration type (grant **Admission**), enter a day, **Publish**, and register as Frieda. Then click **Start** and **Conclude**: Frieda can no longer hand her ticket on or change a seat. Never conclude one of the seven demo events for this; it cannot be undone.

## Good to know

- **Nothing resets by itself.** What you change or delete stays that way. The operator can seed the demo data again; that adds and leaves what exists unchanged. To reset the demo brand, the operator uses `--reset`: it removes the brand completely and seeds it again. Everything you changed or created there is gone then, your orders, tickets and support requests on the demo brand included. Your own accounts stay, but the demo brand is a new one afterwards: an Operator Admin grants **Brand Admin** there again (the command names who held it), and the demo accounts have a new password. On a production instance the command refuses to run.
- **The scheduler is paused while the demo data is seeded.** The instance does its timed work by the real clock, while the data of past events is written by a clock set back to their dates; a running scheduler then closes, say, a tournament signup while it is still being filled, and the seed stops half way. So the command refuses while a scheduler runs, and the operator pauses it for those few minutes. Meanwhile the test instance sends no reminders, enforces no deadlines and runs no waiting room. If a seed stops half way all the same, `--reset` brings the demo brand back complete.
- **The running event is a real weekend.** **Demo-LAN Live** runs from yesterday 10:00 to tomorrow 18:00, counted from the seed. What is "now", such as Clara's shift, the programme or the waiting matches, is true only around that moment. When the event is over, seeding again (operator only) concludes it and adds a fresh **Demo-LAN Live** with a new date. The old edition's competitions stay **Running** afterwards; their GameOps sessions are released.
- **Not seeded** is what belongs to the whole operator: API tokens, notification chains and on-call, login providers, the operator's mail settings and DATEV. The **Waiting room** is set up but switched off; the modules Newsletter and Extensibility are off on the demo brand.
- **GameOps never reaches a real server.** There is no Spawnpoint or TMT2 connection, only three demo servers, one of them switched off. On the test instance the running session is flagged as without a sign of life after about ten minutes (it stays live), and the waiting one fails at its slot ([Game Ops](modules/game-ops.md)).
- **Past events' shoutbox history disappears.** The messages of **Demo-LAN Rückblick** and **Demo-LAN Archiv** are deleted 30 days after the end, so they are empty soon after seeding.
- **Mail and deadlines.** Mail to demo addresses is skipped. The waitlist offer at **Live** is valid for 48 hours from the seed.
- **The instance hosts another brand,** the SXLAN test brand. Its data is not part of the exercises; check at the top of the console which brand you work on and leave it alone unless somebody tells you otherwise. As Operator Admin, operator settings, footer or roles affect it too.
- **For developers:** `php artisan konventix:seed --showcase` creates the same brand locally on `demo.localhost` and takes about a minute and a half; stop Sail's scheduler container for it ([Development › Demo data](../../development.md#demo-data)).

## Further reading

- [Modules at a glance](modules/README.md): a short introduction to every module
- [Core concepts](01-core-concepts.md), [First start](02-first-start.md), [Setting up a brand](03-setting-up-a-brand.md), [Mail](04-mail.md)
- [Payments](05-payments.md), [Roles and users](06-roles-and-users.md), [Legal texts and privacy](07-legal-texts-and-privacy.md)
