# Support (support)

Support is how people report that something is wrong or could be better. A
floating button on every page opens a short form that sends the technical
circumstances along. The team reviews the report in the console, answers and
closes it. It is a report channel with a thread, not a helpdesk product.

**Always on** (cannot be switched off, also on the console itself).

## Who works with it

- Everybody reports: guests, participants, and the team in the console too.
- **Support Desk** and **Brand Admin** review and answer the reports of the brand
  they work on (plus their own reports from the console). **Operator Admin**
  sees the reports of all brands of the instance.
- The reporter's address is masked at first; seeing it takes a right of its own,
  and every look is recorded.

The operator grants roles, see
[Roles and users](../06-roles-and-users.md).

## Where to find it

- Reporting: the button **Feedback** at the bottom right of every page (on narrow
  screens only as an icon).
- Following up: signed in under **My support requests** (`/my/support-requests`)
  in the account menu; as a guest through the link in the confirmation mail.
- Working on it: console, group **Support**: **Support requests**
  (`/admin/support-requests`, with the number of open reports) and,
  for operator users only, **Messaging › Notification chains**: whom a new report
  notifies, and when; see
  [Notifications and on-call](../09-notifications-and-on-call.md).

## Key terms

- **What is this about?** — at least one topic: **Purchase affected**,
  **Something is not visible**, **Something does not work**, **Something looks
  wrong**, **Suggestion**.
- **State** — **Received**, **Seen** (set by Konventix as soon as someone from the
  team opens the report), **In progress**, **Resolved**, **Won't fix**. From the
  last two it only goes back to **In progress**.
- **Internal note** and **Reply to the reporter** — the note stays in the team,
  the reporter reads the reply.
- **Known issue** — a mark that shows everyone about to report something a
  notice (**We know about this**).

## Everyday tasks

**Report something** — Click **Feedback**, pick at least one topic under **What
is this about?**, describe the problem under **What happened?** (at least 10
characters) and click **Send**. Guests give an address if they want an answer.
Keep the reference (eight characters, e.g. `A1B2C3D4`) from the confirmation.
What is sent along is listed in the dialog under **What we send with your
report**.

**Work on a report**

1. Open **Support › Support requests**. The list first shows the open reports;
   filter by **States**, **Categories**, **Assignee** or **Known issue**.
2. Open a report. In the **Triage** card you set the state (only allowed next
   steps are offered), choose a person under **Assignee** or click **Assign to
   me**, and enter the number from your tracker under **External reference**.
3. In the **The report** card choose under **Who reads this** explicitly
   **Internal note — staff only, forever** or **Reply to the reporter — they will
   read it**, write the **Message** and click **Add to thread**. There is
   deliberately no default.

**Make a problem known** — In the **Triage** card, section **Known issue**, tick
the box, fill in **What the banner says** (strangers read it, never the
reporter's own words) and **Save**. Once the report is closed the notice goes
away by itself.

## Good to know

- Status mails and replies only go to people who ticked **You may contact me
  about this report.** The confirmation after sending exists without the tick,
  too.
- A closed report (**Resolved**, **Won't fix**) takes no further replies.
  Konventix deletes closed reports after 180 days (the operator can change the
  period); open ones stay.
- The guest link works for 30 days; after that the page offers **Send me a new
  link** (you need the reference, the link goes to the stored address).
- Reports with **Purchase affected** can raise an alarm with the operator; use it
  for practice only after agreeing.

## Try it on the demo brand

- Sign in as **Anna Demo** and open **My support requests**: Anna has filed a
  report about trouble at check-in, with its thread; it is resolved. Ben (row
  ticket), David (result report) and Emil (transfer) have filed one each too.
  (Whoever set up the demo brand gives you the demo persons' login details.)
- Console, **Support › Support requests**: twelve reports in all five
  categories, with internal notes, replies and external references; a member
  with the role **Support Desk** has worked on them. **Demo-LAN Live** has
  reports from the event (check-in, a seat, a result report, a guest on a phone,
  a declined suggestion), **Demo-LAN Vorverkauf** purchase trouble (a transfer,
  a row ticket, a guest cart, a double bank transfer for a refunded order that was reopened). All have been
  seen or worked on already; you see the state **Received** on a report of your
  own.
- One report is marked **Known issue** (the seat plan loads slowly on older
  phones): open **Feedback** and look, while it is open, for the notice **We
  know about this**.
- File a report yourself (not with **Purchase affected**) and work on it in the
  console.
- The **notification chain** for new reports (whom the instance notifies, and
  when) applies to the whole instance and sits with the operator; without
  settings of its own the default chain applies.

## Further reading

- [Messaging (messaging)](messaging.md): how the report's mails are delivered;
  [Help and FAQ (faq)](faq.md): what visitors see beforehand
- [Compliance (compliance)](compliance.md): data requests the dialog links to
- [Roles and users](../06-roles-and-users.md)
- For developers:
  [`app-modules/support/SPEC.md`](../../../../app-modules/support/SPEC.md); why
  support is always on:
  [ADR-0063](../../../decisions/0063-support-is-always-on.md)
