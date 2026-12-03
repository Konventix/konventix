# Security policy

Konventix handles accounts, tickets, orders and payments for events, so we treat security reports
with priority.

## Supported versions

Konventix is pre-1.0. Only the latest release and `main` receive security fixes.

## Reporting a vulnerability

**Please do not open a public issue for security problems.**

Report privately through GitHub: **Security → Report a vulnerability** on
<https://github.com/Konventix/konventix/security/advisories/new>. If you cannot use GitHub, write to
[hello@konventix.de](mailto:hello@konventix.de) with "Konventix security" in the subject.

Please include:

- the affected version or commit,
- the module or surface (console, public site, `/v1` API, MCP server, a webhook, the container
  image, ...),
- steps to reproduce or a proof of concept,
- the impact you expect (for example: one brand reading another brand's orders, a signed-in page
  served to another visitor, a secret in a log line).

We aim to acknowledge a report within 5 working days and to agree on a disclosure date with you.
We credit reporters in the advisory unless you prefer otherwise.

## Scope

In scope, among others:

- tenant isolation between operators, brands and events,
- authentication, sessions, OAuth and API tokens, roles and permissions,
- personal data of attendees, crew and customers, including exports and subject requests,
- orders, invoices, payments, refunds, coupons and ticket admission,
- the `/v1` API, the MCP server and incoming webhooks,
- anything that leaks credentials or tokens into logs, mails, caches or responses,
- the container image and its build.

Out of scope: vulnerabilities in third-party services and dependencies themselves (please report
those upstream; tell us if Konventix needs a newer version), and installations that deliberately
disable the documented protections.

Please test against your own installation, not against an event that somebody runs with Konventix.
