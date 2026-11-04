# Konventix guide for operators and admins

This guide takes you from a freshly installed Konventix instance to a brand on
which the first event can be created. For organisers there is also a short
introduction to every module and a demo brand to practise on.

1. [Core concepts](01-core-concepts.md) — operator, brand, event; admin console and brand sites
2. [First start](02-first-start.md) — installation, first login, operator settings
3. [Setting up a brand](03-setting-up-a-brand.md) — hosts, appearance, theme, modules, content
4. [Mail](04-mail.md) — transport, sender, quota, test mail
5. [Payments](05-payments.md) — Stripe, other providers, bank transfer and on-site
6. [Roles and users](06-roles-and-users.md) — who may do what
7. [Legal texts and privacy](07-legal-texts-and-privacy.md) — policies, imprint, data requests
8. [Demo brand and test instance](08-demo-brand-and-test-instance.md) — access, events, demo accounts and exercises on the test instance
9. [Notifications and on-call](09-notifications-and-on-call.md) — chains, stages, groups, acknowledging, the on-call roster
10. [Badges at the entrance](10-badges-at-the-entrance.md) — the label, Connect, label stations, lanes, reprints, the pre-printed A6
11. [Connecting Konventix to Claude](11-connecting-konventix-to-claude.md) — the MCP server, approval, disconnecting, blocking clients

Each of the 21 modules also has a short introduction: what it is for, who works
with it, where to find it and how the everyday tasks go. It starts at
[Modules at a glance](modules/README.md).

## Checklist: ready for the first event

- [ ] You can sign in on the admin host under `/admin` ([2](02-first-start.md)).
- [ ] **Operator settings** are complete: legal name, address, tax details ([2](02-first-start.md#operator-settings)).
- [ ] The brand exists, its host points at the instance via DNS, and its home page loads ([3](03-setting-up-a-brand.md)).
- [ ] Logo, favicon and theme are set; the modules you need are switched on ([3](03-setting-up-a-brand.md#modules)).
- [ ] The footer links to the imprint and the privacy policy ([3](03-setting-up-a-brand.md#footer-pages-and-menu)).
- [ ] A **Send test mail to me** has arrived ([4](04-mail.md)).
- [ ] At least one payment method is connected, if anything costs money ([5](05-payments.md)).
- [ ] The placeholder legal texts are replaced with your real ones and published ([7](07-legal-texts-and-privacy.md)).
- [ ] Your team holds its roles on the brand ([6](06-roles-and-users.md)).

Installing and running the instance itself (Kubernetes, database, backups,
monitoring) is covered by the Helm chart (`konventix-helm`, README) and
[`docs/operations.md`](../../operations.md).
