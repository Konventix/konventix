# Messaging (messaging)

Messaging sends what Konventix tells people: confirmations, tickets, invoices,
announcements, notices in the app's inbox and, on request, push messages. As an
organiser you see what went out, adjust mail texts and release addresses that no
longer arrive.

**Always on** (core module, no module switch).

## Who works with it

- **Brand Admin** may do everything in the group **Messaging**; for roles of your
  own the rights can be granted one by one (view the log, read contents, resend,
  change templates, manage the sender, maintain the suppression list).
- Only operator users see the card **Operator’s bounce mailbox** on **Mail
  settings**. Participants operate the bell and their settings themselves.

## Where to find it

Console, group **Messaging**:

- **Mail settings** (`/admin/mail-settings`): sender, transport, quota, test
  mail, see [Mail](../04-mail.md)
- **Notification chains** (`/admin/notifications/chains`) and **On call**
  (`/admin/notifications/on-call`), for operator users only, see
  [Notifications and on-call](../09-notifications-and-on-call.md)
- **Messages** (`/admin/messages`): the delivery log
- **Message templates** (`/admin/messages/templates`)
- **Suppression list** (`/admin/suppressions`)

On the brand, signed in: the bell in the header, the page **Notifications**
(`/notifications`) and the **Notification settings**
(`/settings/notifications`).

## Key terms

- **Channel** — **Email**, **In-app** (bell and inbox) or **Push** (on the
  device).
- **Topic** — kind of message, e.g. **Announcements**, **Payment reminders**,
  **Replies to my comments**. Participants set the channels per topic.
- **Status** in the log — **Queued**, **Held**, **Sent**, **Failed**, **Bounced**,
  **Suppressed** (not sent; the reason is shown, e.g. **Opted out** or **On the
  suppression list**), **Skipped** (**Address can never receive mail**) and
  **Withheld**.
- **Override** — your own text for a template, per brand and language.
- **Suppression list** — addresses a brand no longer sends to. Konventix adds
  them after a hard bounce or repeated soft bounces; the operator sets up the
  bounce mailbox this needs.

## Everyday tasks

**Check whether a mail arrived**

1. Open **Messaging › Messages**, search for the address (**Search recipient
   email…**) and filter by **Status**, **Channel** or **Template** if needed.
2. Open the row: the **Delivery** card shows channel, template, attempts, times
   and the reason. You see the **Rendered mail** only with the right to read
   contents.
3. **Resend** sends a fresh copy. It is not possible while the message is still
   on its way (**Queued**, **Held**), not for **Skipped**, and not while the
   recipient is suppressed.

**Adjust a mail text**

1. Open **Messaging › Message templates** and the template you want (search by
   key or module).
2. Pick the language. The **Default** and **Your override** (with **Subject** and
   **Body**) sit side by side. Simple placeholders such as
   `{{ $name }}` are allowed, as are conditions and loops on fields of the
   message, nothing else.
3. Check the **Preview** (it uses sample data) and store it with **Save
   override**. **Reset to default** undoes it.

**Release an address** — find it in the **Suppression list**, click **Lift
suppression** and confirm. Do this only once the mailbox works again.

**As a participant** — You read notices through the bell or the page
**Notifications** (**Mark all read**, **Archive read**; tabs **Inbox** and
**Archive**). In the **Notification settings** you choose the channels per topic
and store them with **Save preferences**; you switch push on per device with
**Enable on this device**.

## Good to know

- Some topics, such as normal announcements, are collected for up to 30 minutes
  and, when several pile up, delivered as one digest message; between 22:00 and
  08:00 (the person's time zone) they wait until 08:00. Urgent messages bypass
  the collecting window and quiet hours.
- Only a limited number of mails may leave per hour and per day. The rest sits
  as **Held** and goes out automatically, see [Mail](../04-mail.md); bulk mail
  such as announcements uses only a part of it.
- On test systems mail only goes to addresses on the allowlist; all others show
  as **Withheld** in the log. Ask the operator which addresses are allowed.

## Try it on the demo brand

- **Messaging › Messages**: the demo brand's log holds messages in every status,
  two real bounces among them. One of them made a member's address undeliverable
  (**Identity › Users**, filter **Undeliverable**). Mail to the demo addresses
  shows as **Skipped**, because those addresses can never receive mail. Filter
  by **Status** and open one message of each to see reason, attempts and the
  mail.
- **Message templates**: three templates are overridden (their language carries
  the suffix "overridden"): `registration.confirmed`, `support.request-received`
  and `messaging.announcement`. Compare **Default** and **Your override**,
  change the text in the **Preview** and reset it.
- **Suppression list**: four entries, a hard, a soft and a complaint suppression
  and one that has been lifted already.
- **Mail settings**: the demo brand sends through the application's default
  transport; **Send test mail to me** sends you a trial. The operator's mail
  settings are not part of the demo.
- Sign in as **Anna Demo**: the bell holds notices in the inbox. As **David
  Demo** you see in the **Notification settings** how someone has switched mail
  off. (Whoever set up the demo brand gives you the demo persons' login
  details.)

## Reading by script or with Claude

The token API (`/v1`) and the Claude connection can read, and only read: the delivery log (who a mail went to, which template, status and times, never the subject or text), the Sperrliste, the template list (keys and whether your brand overrode them, never the text) and the mail budget. The roles are the console's: `messaging.view-message-log` for the log, `messaging.manage-suppression-list`, `messaging.manage-message-templates` and `messaging.manage-sender-identity` for the other three. Nothing can be sent, resent, lifted or edited this way, and no mail server setting is readable.

- The log and the Sperrliste show e-mail addresses, as the console does. Through Claude each of these reads is recorded in the audit log with you and the application, not with the data.

## Further reading

- [Mail](../04-mail.md): transport, sender, quota, test mail
- [Notifications and on-call](../09-notifications-and-on-call.md): chains,
  acknowledging and the on-call roster for operational notices (operators only)
- [News and announcements (content)](content.md) and
  [Support (support)](support.md): two modules that trigger messages
- [Roles and users](../06-roles-and-users.md)
- For developers:
  [`app-modules/messaging/SPEC.md`](../../../../app-modules/messaging/SPEC.md);
  why delivery works this way:
  [ADR-0041](../../../decisions/0041-messaging-delivery-model.md); bounces:
  [ADR-0084](../../../decisions/0084-bounces-are-collected-from-a-bounce-mailbox.md)
