# Identity (identity)

Identity takes care of a person's account: sign-up, login with password, passkey, Steam or Discord, two-factor protection, profile and sessions. For the team it also covers account administration: locking accounts, merging duplicate accounts, and setting up sign-in providers and single sign-on for the console.

**Always on** — part of every brand's core and cannot be switched off (see [Setting up a brand](../03-setting-up-a-brand.md#modules)).

## Who works with it

- **All guests** maintain their own account and profile.
- **Operator Admin** manages accounts, sign-in providers and the console sign-in. These permissions exist at operator level only; even **Brand Admin** does not have them ([Roles and users](../06-roles-and-users.md)).

## Where to find it

- Console: **Identity › Users**, **Sign-in providers**, **Console sign-in**. **Roles** sits in this group too.
- For every account: in the user menu **Account** and **Settings** with **Profile**, **Security**, **Linked accounts**, **Notifications**, **Privacy** and **Appearance**.

## Key terms

- **Account** — applies to the whole operator: whoever registered on one brand signs in with the same account on every other brand of the operator.
- **Membership** — the link between an account and a brand; roles hang off it.
- **Account state** — **Active**, **Account locked**, **Anonymized** or **Merged**.
- **Profile** — **Username**, **Tagline**, status emoji, links, avatar and banner. **Who can see your profile page**: **Public**, **Internal** or **Event only**.
- **Sign-in provider** — Steam and Discord as an additional way into the account.

## Everyday tasks

**Secure your own account**

1. User menu › **Settings** › **Security**.
2. **Update password**, **Enable two-factor authentication** and create a passkey with **Add passkey**. Under **Sessions**, **Log out other sessions** signs other devices out.

**Lock or unlock an account**

**Identity › Users**, open the account, **Lock account** with a **Reason**; later **Unlock account**.

**Merge a duplicate account**

1. Open the account that should stay.
2. Under **Merge accounts** enter the other account's address in **Other account**, then **Preview the merge**.
3. If the preview fits, **Merge into this account**.

## Good to know

- A lock refuses the next login; existing sessions are not ended by it.
- Merging cannot be undone. It moves registrations, orders, tickets, memberships and roles, closes the other account and sends both addresses a mail. If the same provider (e.g. Steam) is connected to both accounts, disconnect one first.
- Sessions and passkeys apply per brand address: a passkey from one brand does not sign you in on another brand of the operator.
- An address marked undeliverable counts as unverified; the person has to give a new one. Filter: **Undeliverable**.
- Whether guests may register themselves is set under **Platform › Operator** ([First start](../02-first-start.md#operator-settings)).
- Attendee list and seating plan only name a person who agreed in their profile and when the event allows names.

## Try it on the demo brand

The demo accounts use the address `<name>@demo.konventix.invalid` and the user name `demo-<name>`; the shared password is printed once when the demo data is first seeded (ask whoever seeded it). Mail to these addresses never arrives ([Demo brand and test instance](../08-demo-brand-and-test-instance.md)). The 150 members with the address `demo-member-NNN@demo.konventix.invalid` are for looking at only; their password is unusable.

- **Anna** — attendee with a seat at **Demo-LAN Live** (checked in) and **Demo-LAN Vorverkauf**, public profile.
- **Ben** — clan captain with a row ticket at both events.
- **Clara** — helper (role **Helper**).
- **David** — player, team captain in the running tournament at **Demo-LAN Live**.
- **Emil** — buyer with an overdue invoice and an open bank transfer.
- **Frieda** — fresh account without tickets; only the event's attendees see her profile (**Event only**).
- **Hanna** — entrance (role **Entrance Staff**).

Sign in as Frieda and as Hanna and compare what each sees. If you are **Operator Admin**, open **Identity › Users**: one account is locked, two accounts look like duplicates and are there to practise merging on (start with **Preview the merge**), and on a third the address is undeliverable (filter **Undeliverable**).

## Further reading

- [Roles and users](../06-roles-and-users.md) (sign-in providers and console sign-in in detail), [Mail](../04-mail.md)
- [Compliance](compliance.md) (privacy settings), [Platform](platform.md)
- For developers: [`app-modules/identity/SPEC.md`](../../../../app-modules/identity/SPEC.md); for the "why" of operator-wide accounts [ADR-0016](../../../decisions/0016-global-accounts-per-operator.md)
