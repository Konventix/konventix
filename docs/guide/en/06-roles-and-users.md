# Roles and users

## How permissions work

**Roles** decide who may do what in the admin console. A role bundles
permissions and always applies to one scope:

- **Operator level** — out of the box a single role, **Operator Admin**.
  Whoever holds it may do everything the console offers and sees every brand.
- **Brand level** — roles apply only on the brand they were granted on.
  Someone who is "Shop Manager" on brand A has no rights on brand B unless a
  role is granted there.

Brand users pick the brand they work on in the console's brand picker. What
they see follows their roles on exactly that brand.

### What stays with the operator

Some permissions exist only at operator level. They cannot be granted to any
brand role, not even **Brand Admin**; brand users do not see the pages behind
them in the console at all. These stay with the operator:

- **Roles** and **Users** (locking, merging accounts)
- **Brands** with their host names, and switching **Modules** on and off
- **Payments** (**Commerce › Settlement**) and the export for bookkeeping
- **Data requests** and the **Audit trail**
- **API tokens** and the operator settings

So **Brand Admin** may do everything that can be granted to a brand at all, on
its own brand. Whoever should grant roles, switch modules or set up payments
needs an account with an operator role. After an update, `permissions:sync`
reconciles this and removes such permissions from brand roles.

## A brand's default roles

Every brand gets default roles that match its active modules. When a module is
switched on, its roles are added.

| Role | typically for |
| --- | --- |
| Brand Admin | running the brand — everything a brand can be granted (not the operator pages) |
| Moderator | moderating interactions, e.g. comments |
| Registration Desk | handling registrations |
| Shop Manager | maintaining products and the waiting room, viewing orders (no coupons, payments or refunds) |
| Entrance Staff, Entrance Desk | admission control |
| Content Editor | writing news and announcements (not publishing; no pages, menu or footer) |
| Programme Editor | the programme (agenda) |
| Gallery Editor | galleries |
| Tournament Admin, Tournament Desk | tournaments |
| GameOps Operator | game servers |
| Planner | resources and seating plans |
| Resource Desk | booking resources on site and releasing bookings |
| Sponsor Manager | maintaining sponsors, viewing the media library |
| Event Sponsors | choosing an event's sponsors |
| Staffing Lead | leading the staffing plan |
| Helper | the helpers themselves: see the roster, claim shifts |
| Support Desk | support requests |
| FAQ-Redaktion | maintaining the help pages (FAQ) |

Whoever should create coupons, publish posts, or edit pages, menu and footer
needs **Brand Admin** or a custom role with those permissions; **Shop Manager**
and **Content Editor** do not cover them.

New releases can add permissions to default roles; that happens on update
automatically. Once you edit a default role yourself, it counts as
**customized** and is no longer changed automatically.

## Granting roles

Granting roles is a task for operator users. **Identity › Roles**
(`/admin/roles`) shows the roles of the selected brand and who holds them
(**Members**).

1. The person needs an account — they sign up on one of the brands for it.
2. On the role, **Assign to an account**, search for the person, **Assign**.
3. Take it away with **Revoke role from …**.

Create your own roles with **New role** and grant their permissions on the
next screen. Keep roles narrow: the entrance crew needs no access to orders.

## Users

**Identity › Users** (`/admin/users`) lists every account. There you can lock
and unlock an account, or merge two accounts of the same person.

## Protection against bots

Sign-up and sign-in are protected without anything for a visitor to do (#767,
#768, #769). The sign-up form carries a hidden field and a time stamp: a form
sent in under three seconds, or with the hidden field filled, is refused
without creating an account or sending a mail. Sign-up from a Tor exit node
is refused with a note to contact support; signing in over Tor still works.
And after 20 failed sign-ins for one address within an hour, from any number
of devices, further wrong passwords for that address are refused at once; the
right password always signs in, so nobody can lock an account out. If a person is refused by mistake, they
reload the page and try again. The platform dashboard shows the refusals; the
three protections are switched with environment variables, see
`docs/operations.md`, section "Bot protection on sign-up and sign-in".

## Sign-in with Steam and Discord

Under **Identity › Sign-in providers** (`/admin/settings/sign-in`) you decide,
per provider, whether people may **sign up** with it (create an account),
**log in** with it, and **link** it to their account under *Linked accounts*.
Each switch reads **Default (configuration: on/off)** — the deployment's value
(`social.providers.*` in the Helm chart) — or **On** / **Off**, which applies
to every brand. Sign-up needs log-in: while log-in is off, sign-up is off too.

- **Discord** needs a Discord application (see
  [`docs/operations.md`](../../operations.md), "Sign-in providers"). Its
  **Client ID** and **Client secret** come from the deployment or are entered
  here; the client secret and the Web API key are stored encrypted, no credential is
  ever shown again, and
  **Remove** lets the deployment's value apply again. Until both are set,
  Discord is **Unavailable** and offered nowhere, whatever the switches say.
  The card lists the **callback URLs** to register in the Discord application
  — one per brand domain host and one for the console; Discord accepts at most ten.
- **Steam** needs nothing. Its optional **Web API key** adds a display name
  and avatar to a Steam sign-up.

Turning log-in off shows how many active accounts have no other way in (no
password, no passkey, no other provider) and asks first. Those people can use
"Forgot password?" — every account created with a provider has a real
address.

A brand can differ: see [Setting up a brand](03-setting-up-a-brand.md#sign-in-providers).
The console's own login page always uses the values on this page. A
discipline that requires a linked Discord account works only on brands that
offer linking Discord.

## Console sign-in with single sign-on

If your team already uses an identity provider (Authentik, Keycloak, Entra
ID, …), it can sign in to the console with it. The settings are in the
sidebar's Identity group under **Console sign-in**
(`/admin/settings/console-sso`); only the operator holds the permission. It works only together with role
management: whoever sets the identity provider decides who signs in, which is
as powerful as assigning roles. Without role management the connection is
read-only for you.

- **Connection:** issuer URL, client ID and client secret normally come from
  the configuration (Helm). A value you enter here applies instead; every
  field says where the current value comes from. The secret is never shown.
  **Test connection** reads the discovery document and the keys without
  signing anyone in; when it fails, the page only says that it failed. The
  identity provider must be reachable over https. The redirect URL to
  register at the provider is at the top of the page.
- **Group to role mapping:** each row gives a console role to everyone the
  provider puts in that group. The group name must match exactly what the
  provider sends. Without a mapping nobody gets in. The first sign-in creates
  the account, but only when a role is mapped. You can save the mapping only
  if you may also assign roles (the connection needs the same). An existing account with the same address is
  linked when the provider reports the address as verified and the account
  itself has confirmed it; otherwise the sign-in stops and an operator
  administrator has to sort it out.
- **Roles change at the next sign-in.** Take someone out of the group and
  they lose the role at their next single sign-on; open sessions keep it
  until then. Roles you assigned by hand are never touched.
- **Removed at the provider:** if you delete or deactivate someone only at
  the identity provider, Konventix notices at their next single sign-on,
  which never comes. Open sessions therefore stay valid until they expire.
  With **SSO only** switched on, they cannot log in with a password either;
  without it, they still can. To end their access at once, also lock the
  account under **Users**.
- **No second factor from Konventix:** after single sign-on the console asks
  for no two-factor code of its own. The provider handles that.
- **SSO only:** password, passkey and "forgot password" on the console are
  then for the emergency accounts from the configuration only (default: the
  address from the installation). On the login page they sit under
  **Emergency access**. Brand sites do not change. If the provider cannot be
  reached, the password stays closed for everyone else too. If it is down
  and no emergency account is at hand, the technical team can run
  `php artisan identity:console-sso:disable` (see
  [`docs/operations.md`](../../operations.md)).
- **No reset for unconfirmed accounts:** an account that single sign-on
  created, and whose address the provider did not confirm, gets no password
  reset link. The person signs in through the identity provider and confirms
  the address through the normal verification flow.
- On an account's page under **Users** you see whether it is linked to the
  provider and can remove the link with **Remove connection**.

## When a page says "403"

- Check that the brand picker shows the right brand — a role on another brand
  does not count.
- Check under **Roles** that the role has the permission.
- For operator admins after an update: the technical team can run
  `php artisan permissions:sync` (see
  [`docs/operations.md`](../../operations.md)).

Next: [Legal texts and privacy](07-legal-texts-and-privacy.md).
