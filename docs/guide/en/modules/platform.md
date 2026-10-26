# Platform (platform)

Platform is the foundation of Konventix. It knows the brands and their host names, decides which modules a brand uses, and supplies everything a brand shows to the outside: pages made of blocks, menu, footer, theme and media. It also holds the admin console together and runs the live hub for guests on site.

**Always on** — part of every brand's core and cannot be switched off (see [Setting up a brand](../03-setting-up-a-brand.md#modules)).

## Who works with it

- **Operator Admin**: brands, host names, modules, the **Operator** details, **Storage**, the theme catalogue and fonts.
- **Brand Admin**: pages, menu, the brand's own footer entries, media and the theme of their own brand. The default role **Content Editor** covers news, not pages.
- **Moderator**: works the **Moderation** queue (reported content, comments awaiting approval).
- **Guests** see the result; admitted guests also see the live hub.

Which pages only the operator sees is described in [Roles and users](../06-roles-and-users.md).

## Where to find it

- **Platform › Dashboard**, **Brands**, **Media**, **Storage**, **Operator**, **Moderation**.
- **Content › Pages**, **Menu**, **Footer**.
- **Theming › Themes**, **Fonts**. You edit a brand's theme via **Platform › Brands** and there **Theme editor**.
- Public: the home page `/`, further pages under `/pages/<slug>`, the live hub at `/live`.

## Key terms

- **Brand** — a public presence with its own host names, theme and modules ([Core concepts](../01-core-concepts.md)).
- **Page** and **Block** — a page is made of blocks, e.g. **Hero**, **Cards**, **Text**, **Social links**; other modules supply their own, such as **Event hero**, **Countdown**, **Ticket sales**.
- **Slug** — the name in the address; `home` is the home page.
- **Theme** — a brand's colours, shape and fonts, in light and dark mode.
- **Live hub** — the overview for guests who are currently admitted.

## Everyday tasks

**Create a page**

1. **Content › Pages › New page**: brand, **Title**, **Slug**, **Create**.
2. Under **Who may read it** choose **Everyone**, **Members only** or **Registrants only**, tick **Published**, **Show in menu** if needed, and compose the page under **Blocks**.
3. **Save page**; **View page** shows the result.

**Arrange the menu**

**Content › Menu**, pick a brand. Entries are "page", "link" or "group" (one level); reorder by dragging. The modules' own entries (such as **Events**) come first.

**Upload an image**

**Platform › Media › Upload**: brand, file, **Alt text (optional)**. The **Used by** column shows where an image is used; **Delete** removes it for good.

## Good to know

- If someone may not read a page they get a 404 instead of a sign-in prompt. **Registrants only** means people with a confirmed registration for one of the brand's events.
- Public pages are cached briefly: changes reach guests after one to two minutes.
- The operator's footer appears on every brand and cannot be overridden per brand; a brand's own entries follow it.
- If the operator switches a module off, its menu entries and pages disappear for the brand; the data stays.
- The live hub only opens for admitted guests while their event is running. What it shows you decide per event under **Live hub** ([Event](event.md)).

## Try it on the demo brand

- Open **Content › Pages**: the page `home` (titled **Konventix Demo**) holds a hero, the **Event hero** with its capacity bar, a countdown, ticket sales and tickets for **Demo-LAN Vorverkauf**, cards, the latest news, the tournaments, the sponsors and a gallery slider with the pictures of **Demo-LAN Rückblick**. Next to it are **Über die Demo-Marke** (`about`), **Sitzplan** (`seating`, with the **Public seat plan** block) and **Turniere** (`tournaments`).
- **Content › Menu** shows the brand's three own entries **Turniere**, **Sitzplan** and **Hilfe**. In front of them stand the entries the modules add: Home, Events, News, Gallery and Shop.
- **Platform › Brands › Konventix Demo**: host name, active modules (all but Newsletter and Extensibility) and, in the **Theme editor**, the brand's own accent colour; logo, favicon and banner live under **Media**.
- Sign in as Anna Demo ([Identity](identity.md)) and open `/live` while **Demo-LAN Live** is running.

## Further reading

- [Setting up a brand](../03-setting-up-a-brand.md), [First start](../02-first-start.md)
- [Event](event.md), [Identity](identity.md), [Modules at a glance](README.md)
- For developers: [`app-modules/platform/SPEC.md`](../../../../app-modules/platform/SPEC.md); for the "why" of the module switch [ADR-0003](../../../decisions/0003-plugin-registration-vs-activation.md)
