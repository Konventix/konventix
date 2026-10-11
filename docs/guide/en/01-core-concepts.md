# Core concepts

## Operator, brand, event

Konventix organises everything in three levels:

- **Operator** — the legal entity running the instance (for example an
  association). There is exactly one operator per instance. It holds the
  legal details, people's accounts, and the legal texts that apply to every
  brand.
- **Brand** — a public identity with its own hosts, theme, content and set of
  modules, for example `sxlan.de`. An operator can run any number of brands.
- **Event** — a concrete occurrence under a brand, with its own registration
  types, resources and schedule.

Accounts are operator-wide: someone who signed up on one brand signs in with
the same account on every other brand of the operator.

## Admin console and brand sites

Konventix answers on two kinds of hosts:

| | Admin host | Brand hosts |
| --- | --- | --- |
| Example | `admin.example.org` | `www.my-lan.de` |
| Who | operator team, brand teams | participants, visitors |
| What | **Admin console** under `/admin` | public pages, registration, shop |

The admin console exists only on the admin host, never on a brand. There, the
console's brand picker decides which brand you are looking at; on the brand
sites, the host the page is opened under decides it.

## Modules

Every brand gets a base set that is always on — platform, identity, events,
registration, admission, commerce, messaging, compliance, content and support.
Further modules are switched on per brand, such as agenda, community,
competitions, gallery, resources, sponsoring or staffing. A module that is off
is fully invisible on that brand: no menu entries, no pages, no mail.

## Two kinds of team members

- **Operator users** hold a role at operator level (out of the box:
  **Operator Admin**) and see every brand in the console.
- **Brand users** hold roles on individual brands only and see just those
  brands in the console — and on them, only what their roles allow.

More in [Roles and users](06-roles-and-users.md).
