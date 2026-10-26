# Setting up a brand

Brands live under **Platform › Brands** (`/admin/brands`). If the installation
already created a brand, open it there; otherwise create one with **New
brand**.

> Only operator users manage brands, host names and modules. Brand teams do not
> see these pages (see [Roles](06-roles-and-users.md)).

## Details and hosts

The **Details** card holds **Name**, **Slug**, **Currency** and **Language**.
The language is the one the site speaks to guests, and the one your texts on
it count as written in. **Operator default** takes the default language from
the operator settings.

Under **Hosts** add every domain name the brand should answer on (**Add
host**). The first host is the primary one.

- The host must point at the instance via DNS; only then does the page load.
- **Remove host** takes effect immediately: the brand is no longer served
  under that name.

## Appearance and theme

Under **Appearance** upload **Logo (light mode)**, optionally **Logo (dark
mode)**, and the **Favicon** (a square PNG or SVG), then **Save appearance**.

Colours and fonts are set in the brand's **Theme editor** (linked from the
brand page, `/admin/brands/<brand>/theme`). Presets and your own font files are
managed under **Theming › Themes** and **Theming › Fonts**. A theme re-colours
the whole brand site, in light and dark mode.

## Modules

The **Modules** card lists what the brand offers. Kernel and core modules are
**Always on**. Every other module starts switched off on a new brand. Switch on
only what the brand actually uses, then **Save modules**.

| Module | for |
| --- | --- |
| Agenda | the published programme of an event |
| Community | the participant community between events |
| Competition | tournaments and contests |
| Extensibility | access for external programs through the token API |
| FAQ | help pages at `/help` with questions and categories |
| Game Ops | the machinery behind tournament matches, e.g. game servers |
| Gallery | photo galleries |
| Newsletter | opt-in mailing lists; still in preparation, the switch currently does nothing |
| Resources | anything limited that people book, e.g. seats |
| Sponsoring | sponsors and where they are shown |
| Staffing | helpers and their shifts |

Switching a module off hides it on this brand only; its data stays and is back
when you switch it on again. Switching one on creates the module's default
roles on the brand (see [Roles](06-roles-and-users.md)).

**Features** holds switches for features without a module of their own,
currently the **Waiting room** for sale openings with heavy demand.

## Payment

**Default payment method** is the method the checkout ticks in advance, out of
the providers this brand has connected (see [Payments](05-payments.md)). The
payer can still pick another one, and a ticket type can set a default of its
own; a method the items in the cart do not allow is never ticked. Without a
default the checkout ticks the first method on offer. Invoice cannot be the
brand's default, it is chosen per ticket type. If you later disconnect the
provider you chose, the setting stays and is marked *not connected* until you
change it; the checkout ignores it meanwhile.

**Repayment window (days)** sets how long a payer has to pay back money that
was reversed (a returned direct debit, a lost chargeback) before the order is
cancelled. An order whose ticket was already used at admission is never
cancelled; it becomes an open receivable instead.

## Sign-in providers

The card **Sign-in with Steam and Discord** sets, per provider, whether
people may sign up, log in and link their account **on this brand**. **Like
the operator** follows **Identity › Sign-in providers**
([Roles and users](06-roles-and-users.md#sign-in-with-steam-and-discord));
**On** / **Off** overrides it here. Only operator users see the card.

## Footer, pages and menu

Under **Content** you build the brand's public site:

- **Pages** — your own content pages, e.g. imprint, directions, FAQ.
- **Menu** — the brand's main navigation.
- **Footer** — links and columns at the bottom of every page. The version of
  the instance (major and minor only, e.g. "Version 0.34") is a block in the
  first column; move it, reword it or delete it like any other block.

Images and files for pages and posts do not live here but in the group
**Platform** under **Media**.

> **Imprint and privacy in mail:** Konventix copies footer links whose label
> contains "Impressum"/"Imprint" or "Datenschutz"/"Privacy" into the footer of
> every mail. Add both links to the footer before the first mail goes out.

Next: [Mail](04-mail.md).
