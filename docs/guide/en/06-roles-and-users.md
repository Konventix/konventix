# Roles and users

## How permissions work

**Roles** decide who may do what in the admin console. A role bundles
permissions and always applies to one scope:

- **Operator level** — out of the box a single role, **Operator Admin**.
  Whoever holds it may do everything and sees every brand.
- **Brand level** — roles apply only on the brand they were granted on.
  Someone who is "Shop Manager" on brand A has no rights on brand B unless a
  role is granted there.

Brand users pick the brand they work on in the console's brand picker. What
they see follows their roles on exactly that brand.

## A brand's default roles

Every brand gets default roles that match its active modules. When a module is
switched on, its roles are added.

| Role | typically for |
| --- | --- |
| Brand Admin | running the brand — may do everything on it |
| Moderator | moderating interactions, e.g. comments |
| Registration Desk | handling registrations |
| Shop Manager | products, orders, coupons |
| Entrance Staff, Einlass | admission control |
| Content Editor | pages, menu, footer |
| Programme Editor | the programme (agenda) |
| Gallery Editor | galleries |
| Tournament Admin, Tournament Desk | tournaments |
| GameOps Operator | game servers |
| Planner | resources and seating plans |
| Sponsor Manager | maintaining sponsors |
| Event Sponsors | choosing an event's sponsors |
| Staffing Lead | leading the staffing plan |
| Helper | the helpers themselves: see the roster, claim shifts |
| Support Desk | support requests |

New releases can add permissions to default roles; that happens on update
automatically. Once you edit a default role yourself, it counts as
**customized** and is no longer changed automatically.

## Granting roles

**Identity › Roles** (`/admin/roles`) shows the roles of the selected brand and
who holds them (**Members**).

1. The person needs an account — they sign up on one of the brands for it.
2. On the role, **Assign to an account**, search for the person, **Assign**.
3. Take it away with **Revoke role from …**.

Create your own roles with **New role** and grant their permissions on the
next screen. Keep roles narrow: the entrance crew needs no access to orders.

## Users

**Identity › Users** (`/admin/users`) lists every account. There you can lock
and unlock an account, or merge two accounts of the same person.

## When a page says "403"

- Check that the brand picker shows the right brand — a role on another brand
  does not count.
- Check under **Roles** that the role has the permission.
- For operator admins after an update: the technical team can run
  `php artisan permissions:sync` (see
  [`docs/operations.md`](../../operations.md)).

Next: [Legal texts and privacy](07-legal-texts-and-privacy.md).
