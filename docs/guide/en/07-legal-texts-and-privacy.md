# Legal texts and privacy

> This chapter explains the features, not the law. Agree the content of your
> texts with your legal counsel.

## Policies

Terms of participation, withdrawal information and the privacy policy live
under **Compliance › Policies** (`/admin/policies`). The installation creates
all three as **placeholders**; replace them before the first sale.

In the privacy policy, link the public data request form, `/privacy/request`,
in the section on the rights of data subjects (see
[Data requests](#data-requests)). Placeholder texts created before 0.29.3
still name `/privacy/requests` — the correct path is `/privacy/request`.
Since 0.29.3 the footer ("Meine Daten anfragen"), the login page and the
feedback dialog link the form as well.

The operator's texts apply to every brand. A brand inherits them as long as it
publishes no version of its own.

Every policy has **Versions**:

1. **New version** or **Create draft**, write the text in Markdown
   (**Show preview** shows the result).
2. Set **Effective from** and **Save draft**. A draft without a date cannot be
   published.
3. **Publish this version**. From the effective date on, the text is served
   under its public URL; before that, the URL answers 404.

A published version is frozen — people agreed to exactly that text. Changes
are always a new version.

**Requires explicit agreement:** when set on a policy, everyone has to agree
to a new version before they can continue. Publishing a new version asks
everyone again — use it for material changes, not typo fixes.

## Imprint

The imprint is an ordinary page under **Content › Pages**, linked from the
**Footer**. How mail picks it up is described under
[Footer, pages and menu](03-setting-up-a-brand.md#footer-pages-and-menu).

## Privacy in day-to-day operation

- **Data requests** (`/admin/subject-requests`) — handle people's access and
  erasure requests (see below).
- **Retention** (`/admin/retention`) — how long which data is kept; you create
  and edit the rules here.
- **Audit trail** (`/admin/audit`) — who changed what in the console. Only
  operator users see it.

### Data requests

People file a request in two ways: through the public form at
`/privacy/request`, which every brand address provides and which needs no
account, or in the **Privacy settings** of their account. With the form, the
person receives a mail with a confirmation link (valid for 24 hours). Only when
they open it does the request start, and with it the statutory deadline.

You handle requests under **Compliance › Data requests**. The list shows the
**Deadline** of each request. Brand teams do not see the page; only operator
users handle data requests. Inside a request you have:

- **Re-dispatch fan-out** — asks the modules again, for instance when a module
  was added after the request opened,
- **Refuse request** (with a legal ground),
- **Accept withdrawal** — for a request to withdraw a consent,
- **Download archive** — the collected disclosure about one person.

The archive is available for a limited time (**Download available until …**)
and holds all of the person's data; treat it like the disclosure itself.

Back to the [overview and checklist](README.md).
