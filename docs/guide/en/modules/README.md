# Modules at a glance

Konventix consists of 21 modules. Each module has a short introduction here for organisers: what it is for, who works with it, where to find it, the key terms, two to four everyday tasks and what people tend to trip over. At the end of every page you find what you can try on the demo brand **Konventix Demo**. It has one event per phase (from draft to archive) and demo accounts for guests, helpers and the entrance. Access, accounts, events and exercises are described in [Demo brand and test instance](../08-demo-brand-and-test-instance.md).

The grouping follows the [module map](../../../architecture/module-map.md). Whether a module is always on or switched on per brand is stated on every page; you switch modules under **Platform › Brands** ([Setting up a brand](../03-setting-up-a-brand.md#modules)).

## Kernel — always on

| Module | what for |
| --- | --- |
| [Platform (platform)](platform.md) | brands and host names, pages, menu, footer, theme, media, live hub |
| [Identity (identity)](identity.md) | accounts, login, profile, locking and merging accounts |
| [Event (event)](event.md) | events with a life cycle, venues, public pages |
| [Compliance (compliance)](compliance.md) | policies and agreements, data requests, retention, audit trail |
| [Messaging (messaging)](messaging.md) | mail and notifications, templates, delivery log, suppression list |
| [Support (support)](support.md) | guests' support requests and how they are handled |

## Core — always on

| Module | what for |
| --- | --- |
| [Registration (registration)](registration.md) | registration types, quotas, waitlist, entry conditions |
| [Admission (admission)](admission.md) | tickets and handing them on, check-in at the entrance, attendee list |
| [Commerce (commerce)](commerce.md) | orders, payments, coupons, shop and pickup, cash desk |
| [Content (content)](content.md) | news and announcements |

## Switchable — per brand

| Module | what for |
| --- | --- |
| [Staffing (staffing)](staffing.md) | helpers, teams and shifts |
| [Resources (resources)](resources.md) | everything limited that gets booked: seats, hall plan, seating plans |
| [Competition (competition)](competition.md) | tournaments and competitions with sign-up, brackets and results |
| [Game Ops (game-ops)](game-ops.md) | the technology behind matches, e.g. game servers |
| [Agenda (agenda)](agenda.md) | an event's published programme |
| [Community (community)](community.md) | exchange between attendees: chat, shoutbox, profiles |
| [Sponsoring (sponsoring)](sponsoring.md) | sponsors and where they are shown |
| [Gallery (gallery)](gallery.md) | photo galleries |
| [FAQ (faq)](faq.md) | help pages with questions and categories |
| [Newsletter (newsletter)](newsletter.md) | mailing lists with opt-in; still in preparation, the switch has no function yet |
| [Extensibility (extensibility)](extensibility.md) | access for external programs through the token API |

## Cross-cutting topics

| Topic | what for |
| --- | --- |
| [Abandoned checkouts](abandoned-checkouts.md) | what an abandoned checkout is, where to find it and why it sends no mails any more (Commerce and Registration) |
| [Badges at the entrance](../10-badges-at-the-entrance.md) | the pre-printed A6 and the label printed on demand, label stations, lanes, reprints, Connect (Admission and Community) |
| [Notifications and on-call](../09-notifications-and-on-call.md) | chains, stages, acknowledging and the on-call roster for operational notices (Messaging, operators only) |

## Which role sees what

The console's menus follow the signed-in person's roles and the modules the selected brand has switched on. What only the operator sees (brands, modules, users, roles, settlement, data requests, audit trail), and which default role is meant for what, is described in [Roles and users](../06-roles-and-users.md). On the demo brand all organisers have **Brand Admin**, some also **Operator Admin**; if a menu entry a page mentions is missing, the role is usually the reason.
