# First start

## Installation

Konventix is installed with the `konventix-helm` chart. The chart sets the
instance up on first install when you fill in the `install` block of the
values:

```yaml
install:
  enabled: true
  operatorName: "My Association e.V."
  adminHost: admin.example.org      # host of the admin console
  adminEmail: admin@example.org     # first admin account
  passwordSecret:
    name: konventix-install          # Secret holding KONVENTIX_ADMIN_PASSWORD
  brandName: "My LAN"                # optional, always together with brandDomain
  brandDomain: www.my-lan.de
```

The password never goes into the values; it lives in a Kubernetes Secret.

Without Helm (or to add something later) the same step runs as a command:

```sh
KONVENTIX_ADMIN_PASSWORD='…' php artisan konventix:install \
  --operator-name="My Association e.V." \
  --admin-host=admin.example.org \
  --admin-email=admin@example.org \
  --brand-name="My LAN" --brand-domain=www.my-lan.de
```

The command may run any number of times; what already exists is left as it
is. `--reset-admin-password` sets a forgotten admin password again.

The setup creates:

- the **operator** with its admin host,
- the **Operator Admin** role and the first admin account holding it,
- optionally the first **brand** with its host,
- the signing keys for admission tickets,
- **placeholders** for the terms of participation, withdrawal information and
  privacy policy. Replace them before you sell anything (see
  [Legal texts](07-legal-texts-and-privacy.md)).

> **DNS:** the admin host and every brand host must point at the instance
> before you can open them in a browser.

## First login

Open `https://<admin-host>/admin` and sign in with the email address and
password from the installation. You land on the console's **Dashboard**. The
sidebar groups the menu, for example **Platform**, **Identity**, **Content**,
**Commerce**, **Messaging** and **Compliance**.

## Searching the console

The field at the top of the sidebar does two things. **Typing** filters the menu
and sends nothing. To search the content, press **Enter** or the **search
button** in the field; a row **Search everything for “…”** also appears at the
top of the filtered menu, even when no menu item matches.

The search opens as a palette over the page and then follows your typing: it
starts from two characters, after a short pause. Results are grouped by kind
(users, events, venues, and the other modules' content as they join), each group
with its count; the chips above filter by kind, and **All 12** under a group
shows the whole group. Menu items that match appear as their own group. A hit on
an id or number sits on top as the **Exact match**. Use the arrow keys to move,
**Enter** to open and **Esc** to close; focus goes back to where you were. On a
phone the palette fills the screen.

The search forgives typos and accents: "muller" finds "Müller", "weiss" finds
"Weiß", and a name that is spelled a little differently ("Lindkvist" for
"Lindqvist") is found when nothing matches exactly. It also reads the long texts
(news, answers, descriptions, rules, support messages) word by word and shows the
passage where it found your words. Ids and numbers must be typed right.

**Where it searches:** everything you may see. An operator-level person searches
all brands of the operator, a person with roles on single brands only the brand
selected in the top bar. **Search in** narrows that to the selected brand or the
selected event; it never widens it. You only get results for what you may read
anywhere else in the console, and a role taken away stops showing results with
your next search. **Open as a page** shows the same results as a page
(`/admin/search?q=…`), and **Back** returns to where you were.

The audit log records, without the search text, who searched, when, and how many
results came back whenever personal data was among them (for example users).

## Keyboard shortcuts

The console uses the keys other sites use, such as GitHub and GitLab. They only
open a page or a dialog, and never change anything. Press **?** to see the list
that applies to you.

| Keys | What it does |
|---|---|
| **?** | Shows the list of shortcuts |
| **/** or **s** | Puts focus in the search field of the sidebar (or opens the search palette when the sidebar is collapsed or closed) |
| **Ctrl+K** (**Cmd+K** on a Mac) | Opens the search palette |
| **Ctrl+B** (**Cmd+B** on a Mac) | Shows or hides the sidebar |
| **Esc** | Closes the dialog or palette that is open. In the search field it clears the text and leaves the field. After a shortcut it removes the focus ring around the page. |
| **g**, then a letter | Goes to an area: **g d** Dashboard, **g e** Events, **g o** Orders, **g r** Registrations, **g s** Staffing, **g c** Competitions, **g u** Users, **g n** Content, **g m** Messages, **g g** Game servers, **g h** Support requests, **g t** Registration types, **g p** Galleries, **g i** Products, **g l** Plan view, **g k** Coupons, **g v** Venues, **g b** Brands, **g a** Audit trail, **g q** Queues. Only the areas a person may open have a key. |

The letters are shown next to the menu entries in the sidebar and in the
palette's menu hits. An entry you cannot open has no key. After **g** you have
one second to press the letter.

Single keys stay silent while you type in a field, while a dialog is open, with
Ctrl, Alt or Cmd held, and on the seat plan editor, which has keys of its own.
They follow the letters printed on your keyboard, so other layouts work.

**Switching the single keys off:** in the console open your account menu, then
**Account** (the profile settings), and untick **Use single-key shortcuts in
the admin console**. This is saved per account and is on by default. The switch
is not shown on brand sites. **Ctrl/Cmd+K** keeps working when the single keys
are off.

## Operator settings

Under **Platform › Operator** (`/admin/settings/operator`) you maintain what
applies to the whole instance:

- **Name** and **Legal name**, address — shown on invoices and in legal texts.
- Tax details: VAT ID or the small-business rule (§ 19 UStG).
- **Default language**, date and time format.
- **Let visitors create accounts** — opens or closes public sign-up. Existing
  accounts keep signing in. When sign-up is closed in the instance
  configuration (`SIGNUPS_ENABLED=false`, typical for test systems), the
  console says so next to the switch, and the switch has no effect.
- **Token API enabled** — only needed when external programs should access
  Konventix with API tokens (**API tokens**, `/admin/settings/api-tokens`).
  For this you can optionally set a separate API host (`--api-host`, or the
  chart value `install.apiHost`); it must differ from the admin host and from
  every brand domain.

Next: [Setting up a brand](03-setting-up-a-brand.md).
