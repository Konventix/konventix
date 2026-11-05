# News and announcements (content)

This is where the brand writes its news: news for everyone and announcements that
also reach people actively (in the app and by mail). An entry starts as a draft,
is published at once or scheduled for later, and can be withdrawn or archived.

**Always on** (core module, no module switch).

## Who works with it

- **Content Editor** writes and edits entries but does not publish. **Brand
  Admin** may also publish, schedule, withdraw and archive, as may any role the
  operator gives that right.
- **Moderator** reviews comments. Guests and participants read; commenting needs
  an account.

The operator grants roles, see
[Roles and users](../06-roles-and-users.md).

## Where to find it

- Console: **Content › Content** (`/admin/content`). The group **Content** also holds pages, menu and footer of the
[Platform](platform.md); media live under **Platform › Media**.
- On the brand: the menu entry **News** (`/news`), a post at `/news/<slug>`; for
  your own pages there is the block **Latest news**.
- Urgent announcements show as a banner on every page (with **Dismiss
  announcement**), the current ones in the live hub (`/live`) in the card
  **Announcements**.

## Key terms

- **Type** — **News**, **Announcement** or **Static page**. The news list shows no
  entries of the type static page.
- **State** — **Draft**, **Scheduled for publication**, **Published**,
  **Unpublished**, **Archived**.
- **Visibility** — **Everyone** or **Logged-in users**. Someone who may not read an
  entry gets a "not found" page.
- **Urgency** (announcements) — **Normal** or **Urgent**. Urgent shows the banner
  and bypasses the collecting windows and quiet hours of messaging.
- **Notify** (announcements) — whom the message reaches: **All members of the
  brand**, **Confirmed registrants of the event** or **Ticket holders of the
  event**; independent of who may read the page. The last two need an **Event
  ID**; you find it in the address of the event in the console
  (`/admin/events/<ID>`).

## Everyday tasks

**Publish a news post**

1. Choose **Content › Content › New entry**: **Brand**, **Type**, **Title**,
   **Slug** (follows the title), **Create**. The entry is a draft.
2. Write **Teaser** and **Body** (plain text, line breaks are kept, no
   formatting), tick **Allow comments** if wanted, **Save**.
3. In the **Publication** card click **Publish**. For later, first enter a time
   under **Publish at (leave empty for now)**; the button then reads **Schedule
   publication**. The post is live within a minute of that time.

**Send an announcement**

1. Create an entry of the type **Announcement** and set **Urgency** and
   **Notify**. With **Send the full text by mail** the mail carries the text,
   otherwise only title and link.
2. Save, then send a trial in the **Mail** card: addresses into the field **Test
   recipients (one address per line, up to 10)**, then **Send test**. A test
   publishes nothing.
3. **Publish**. While **Notify (in-app and by mail)** stays ticked the message
   goes out; untick it to publish silently. The **Mail** card counts the sending
   (**Sent**, **Queued**, **Held** …).

**Take it back** — **Unpublish** removes the entry from the site, **Archive** does
so for good.

## Good to know

- A **Content Editor** sees the buttons for publishing but is turned away.
- If a published entry changes its **Slug**, existing links stop working.
- A scheduled entry that you unpublish does not go live by itself; an archived one
  does not come back.
- With many recipients the mail quota spreads the sending over hours; the **Mail**
  card says when it is expected to be done. See [Messaging](messaging.md).
- You switch comments on per entry; they are reviewed under **Platform ›
  Moderation** (button **Moderation queue** on the entry).
- Fixed pages such as the imprint belong under **Content › Pages**.

## Writing by script or with Claude

The token API (`/v1`) and the Claude connection can list, read, create, change, publish, unpublish and archive entries, with the same Content roles as the console: `content.view-entries` to read, `content.manage-entries` to create and change, `content.publish-entries` to publish, unpublish and archive. There is no delete, no test mail and no comment handling.

- **Publishing sends no mail unless the call says `notify: true`.** This is the opposite of the console, where the **Notify** box is ticked. With `notify: true` an announcement writes to its whole notification audience (members, registrants or admitted people) once, as an in-app notice and a mail, and nothing recalls it. A scheduled publication keeps the choice and mails, or not, when it goes live; the entry shows it as `notifyOnPublish`.
- A new entry is always a draft. A token has no person, so such an entry has no author; through Claude you are the author.
- Every write is in the audit log with the token or you as the actor, including whether mail was asked for. With `dryRun` a call is tried and rolled back: nothing is saved, nobody is mailed and no audit entry is written.

## Try it on the demo brand

- At **Demo-LAN Vorverkauf** open the **News**: "Vorverkauf gestartet" is
  published, with a comment thread including an answer from the editors, a spam
  comment that was removed and a reported one waiting under **Platform ›
  Moderation**. Next to it are a post waiting in the console with the state
  **Scheduled for publication**, one for **Logged-in users** only and one that
  was published and then taken back (**Unpublished**).
- **Demo-LAN Live** has a welcome post with comments and an urgent announcement
  to the admitted (banner and live hub). Look in the console at how **Urgency**
  and **Notify** are set.
- **Demo-LAN Rückblick** has a post written after the event, with comments,
  **Demo-LAN Archiv** three posts, two of them archived, **Demo-LAN
  Ankündigung** a teaser and **Demo-LAN Planung** a draft nobody released. The
  cancelled **Demo-Turniertag** has a cancellation message to the registered
  people.
- Write a news post of your own, schedule it for two minutes from now and watch
  it go live.

## Further reading

- [Messaging (messaging)](messaging.md): how an announcement is delivered
- [Event (event)](event.md), [Registration (registration)](registration.md) and
  [Admission (admission)](admission.md): what an entry is tied to and who counts
  as "Confirmed registrants" or "Ticket holders"
- [Setting up a brand](../03-setting-up-a-brand.md#footer-pages-and-menu): pages,
  menu, footer
- For developers:
  [`app-modules/content/SPEC.md`](../../../../app-modules/content/SPEC.md); why
  one publishing model carries several types:
  [ADR-0023](../../../decisions/0023-content-entry-with-typed-side-tables.md)
