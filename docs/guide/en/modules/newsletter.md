# Newsletter (newsletter)

Newsletter is meant to give a brand opt-in mailing lists without being a sending
system itself. **Today the module is only a scaffold: there is no page, no menu
entry and no function.** This page tells you what the switch does (nothing) and
what is planned.

**Switchable per brand** (module switch, see
[Setting up a brand](../03-setting-up-a-brand.md#modules)). The switch currently
has no effect.

## Who works with it

Nobody, because there is nothing to operate yet. Operator users handle the
switch; the module brings no default role.

## Where to find it

Only as the switch **Newsletter** in the **Modules** card under **Platform ›
Brands**. Nothing appears in the console or on the brand, even with the switch
on.

## Key terms

Everything here is plan, not reality:

- **Opt-in** — the explicit sign-up to a list.
- **List** and **Subscription** — a brand's mailing list and who is on it,
  including where the sign-up came from.
- **Provider** — the external newsletter system (Listmonk first), where campaigns
  are written and sent.

## Everyday tasks

There are none today. If you want to write to participants:

1. Messages about an event to members, registered people or ticket holders you
   can already send as an **Announcement**, see
   [News and announcements](content.md).
2. A newsletter with an opt-in list for interested people is not possible yet.

## Good to know

- Switching the module on creates no roles, pages, blocks or mails.
- The specification is provisional. Planned are lists per brand, a sign-up form
  with a page block, and synchronisation with the external system; writing and
  sending campaigns stays over there. Open questions include double opt-in and
  where the consent is stored.
- According to the roadmap the module belongs to phase 3, after the release
  scope. That promises no date.
- The platform's system mail ([Messaging](messaging.md)) and the newsletter stay
  separate.

## Try it on the demo brand

There is nothing to try here: the demo brand deliberately does not switch the
module on. As Operator Admin you see the switch **Newsletter** in the **Modules**
card under **Platform › Brands**; switching it on changes nothing visible.

## Further reading

- [Setting up a brand](../03-setting-up-a-brand.md#modules): the module table
- [Messaging (messaging)](messaging.md) and
  [News and announcements (content)](content.md): what sends messages today
- For developers:
  [`app-modules/newsletter/SPEC.md`](../../../../app-modules/newsletter/SPEC.md)
  and the [roadmap](../../../ROADMAP.md)
