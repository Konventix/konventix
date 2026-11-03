# Notifications and on-call

Some events a person must not miss: a new support report, a failed payment, a
sold-out quota, a payment reversal. Konventix does not send such operational
notices to everybody at once. It runs them through a **chain**: first the people
of stage 1 and, if nobody reacts, after a wait the people of the next stage.
Who is on call comes from an **on-call roster**. This applies to the whole
instance and sits with the operator.

Mails and notices to guests, such as tickets or invoices, do not run through
chains; [Mail](04-mail.md) covers them. The technical alerts (monitoring,
Alertmanager) are a separate system too.

## Where to find it

Both are visible to operator users only (the permission
`messaging.manage-notice-chains`; the **Operator Admin** role has it, and so does any role that could set up Support's escalation before):

- **Messaging › Notification chains** (`/admin/notifications/chains`)
- **Messaging › On call** (`/admin/notifications/on-call`)

The old page **Support › Escalation** is gone; its link leads to the
notification chains with Support's notice type picked.

## Key terms

- **Notice type**: a kind of operational notice a module registers, for example
  **New support request** or the Commerce notices such as **Payment failed**.
  On the page you pick the type you want to set up.
- **Chain** and **stage**: the order in which people are notified. Stage 1 can
  fire at once or after a delay (in minutes after the notice came in), every
  further stage 5 to 10,080 minutes after the previous one, as long as nobody
  has reacted. At most ten stages.
- **Targets of a stage**: single people, **groups**, **roles** and **Whoever is
  on call**, in any mix (at least one entry). Roles and groups change who is
  notified without you editing the stages. A stage can be limited to certain
  brands; notices of other brands skip it.
- **Night pause**: a switch per stage. A stage that would fall between 22:00 and
  08:00 fires at 08:00; the time counts in the brand's timezone, for a notice
  without a brand in the instance's.
- **Group** (notice group): a named list of people you can use in several stages
  and notice types. Deleting a group removes it from every stage.
- **Delivery mode** per notice type: **Chain** (as described), **Daily summary**
  (the notice is collected and reported once a day), **In-app only** (stage 1
  sees it in the inbox at once, no mail, no further stage) and **Off** (nothing
  is recorded or sent).
- **Acknowledge**: the first person who clicks **Acknowledge** stops the further
  stages. The other recipients see "Acknowledged by … at …".
- **On call**: the plan of who is reachable when, and the stage target **Whoever
  is on call**, which looks it up when the stage fires.

## How a notice runs

1. A module reports something, for example a failed payment. The same thing is
   reported only once, however often the module notices it.
2. Stage 1 notifies its people by mail and in the console inbox, at once or after
   its delay.
3. If nobody reacts, stage 2 follows after the wait, then 3 and so on. A person
   is notified at most once per notice, even when they are in two stages. Someone
   who may not see the notice is skipped, and the history says so.
4. As soon as somebody acknowledges (or, for Support, reacts to the report), no
   further stage follows.

You see the history with stage, time, recipients, skipped people and
acknowledgement on the notice itself; for Support, in the **Notified** card.

## Without setup: the default chains

As long as you save nothing for a notice type, a default chain applies; the page
shows it as **Default chain**.

- **Support**: stage 1 the operator admins, at once. Stage 2 the brand's support
  triage holders after 240 minutes, with night pause. A report from the console
  has stage 1 only.
- **Commerce** (all notice types): stage 1 the operator admins, at once. Stage 2
  everybody who may manage products on the brand, after 240 minutes, with night
  pause.

The default holds only until you save something better. For real payment
problems it is worth doing: without a chain of your own they reach the operator
admins first and only them.

## Everyday tasks

**Set up a chain**

1. Open **Messaging › Notification chains** and pick the **Notice type**.
2. Choose the **Delivery mode**.
3. Click **Add a stage**. Enter the minutes (**Minutes after the notice was
   raised** for stage 1, **Minutes after the previous stage** for the others),
   add people, groups, roles or **Whoever is on call**, and set the **night
   pause** if needed. The arrows change the order.
4. Save. The page warns when a stage notifies nobody or somebody could not see
   the notice on the brand.

A suggestion for payment notices on sale day: stage 1 the on-call roster, at
once. Stage 2 the group "Sales team" after 30 minutes. Stage 3 all brand admins
after 240 minutes, with night pause.

**Create a group**: In the **Notice groups** area of the page click **Add a
group**, give it a **Group name**, add people and click **Create group**.

**Maintain the on-call roster**

1. Open **Messaging › On call**. At the top **On call now** shows who is
   reachable at the moment and whether the weekly pattern or an exception sets
   it.
2. In the **Weekly pattern** enter, per weekday, start, end and the people. A
   slot that ends at or before its start runs past midnight into the next day.
   Save the weekly pattern.
3. Under **Exceptions** add a swap, a holiday or an event weekend: a time range
   and the people who are on call instead. An exception replaces the pattern in
   its range and covers at most 366 days.
4. Check the **Gaps** card: it shows when nobody is on call in the next seven
   days.

The times are on the clock of the timezone printed beside the grid: the one most
of the operator's brands share.

**Acknowledge**: In the bell or on the **Notifications** page click
**Acknowledge** on the notice, or open the link in the mail (valid seven days).
You can only acknowledge notices you may see.

## The daily summary

With the delivery mode **Daily summary** there is no single notice. At 08:00 in
the brand's timezone one mail goes to the people of stage 1. If there was
nothing to report, none comes. That is how the notice type **Abandoned checkouts**
is set: the count and total of the previous day's abandoned checkouts, plus
buyers who abandoned repeatedly and bought nothing since, and a link to the list
([Abandoned checkouts](modules/abandoned-checkouts.md)).

## What a gap means

If nobody is on call when a stage with **Whoever is on call** fires, the stage
counts as reached with nobody notified. The history says "Nobody was on call;
the next stage followed at once", and the next stage follows without waiting. A
gap therefore does not lose the notice, but it shortens the chain. Do not end a
chain on a stage that can have a gap; end it on people or a role. A stage's
night pause applies to the on-call target as well.

## Good to know

- A changed chain applies to stages that have not fired yet; what was sent stays
  in the history.
- Support has no Acknowledge button: any reaction (opening the report, assigning
  it, replying, changing the state) stops the chain.
- For the technical team, setting up chains and the roster after an update is in
  [`docs/operations.md`](../../operations.md#notification-chains-and-on-call-0370).

Back to the [overview](README.md).
