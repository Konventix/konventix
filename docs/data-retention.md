# Data retention: one row per kind of data (#699)

What Konventix keeps, why, for how long, and on what legal basis. The machinery is Compliance's retention rules (ADR-0029, D-CPL-01): a rule names a *category*, the module that owns the data deletes it when `RetentionPeriodElapsed` arrives.

**Everything added in #699 is off.** A cleanup does nothing until an operator creates a rule for its category in the Compliance console (`/admin/retention`). Before that, run the dry-run report, which counts per kind and brand and never prints a name:

```
php artisan compliance:retention-report                              # every category with a counter
php artisan compliance:retention-report --category=admission.check-ins --months=24
```

A category with no rule is counted with the period proposed below; `--months` overrides it. The report changes nothing.

| Kind of data | Category | Purpose | Period (proposal) | Clock | Legal basis | State |
|---|---|---|---|---|---|---|
| Audit trail | `compliance.audit-trail` | Accountability for privileged actions | 36 months | record age | Art. 6(1)(f) GDPR, D-CPL-01 | rule seeded, on |
| Delivery log and bounces | `messaging.delivery-log` | Show a mail was sent, diagnose failures | 12 months | record age | Art. 6(1)(f), D-CPL-01 | rule seeded, on |
| Entry-condition declarations | `registration.entry-condition-assertions` | Door check of an age or similar condition | operator's choice | event concluded | Art. 6(1)(b)/(f), D-REG-23 | no rule, off |
| Billing details on registrations and waiting-list entries | `registration.billing-fields` | Request the settlement, address ticket mail | 12 months after the event | event concluded | Art. 6(1)(b); the invoice holds its own snapshot (§147 AO), so the copy has no purpose after the event | new, no rule, off |
| Check-ins (scans at the door) | `admission.check-ins` | Door control, refund block, support | 24 months after the event | event concluded | Art. 6(1)(b)/(f) | new, no rule, off |
| Presence rows | `admission.presence` | Live hub access during the event | 3 months after the event | event concluded | Art. 6(1)(b) | new, no rule, off |
| Archived invoice and credit-note documents | `commerce.invoice-documents` | Statutory record | 120 months, never below ten years | calendar year of issue | §147 AO, GoBD, Art. 17(3)(b) GDPR | new, no rule and `COMMERCE_INVOICE_RELEASE_ENABLED=false`, off |
| Abandoned checkouts | `commerce:purge-abandoned-checkouts` | none after 30 days | 30 days | abandonment | D-CHK-06 | own job, on |
| Support requests | `support:purge-requests` | Answer a request | 180 days after close | closed | Art. 6(1)(b)/(f) | own job, on |
| Community rooms | `community:sweep-rooms` | Event chat | 30/90 days after close | event concluded | D-COM-05 | own job, on |
| Failed queue jobs (carry the recipient address of a failed mail) | `queue:prune-failed` | Look at a failure | 14 days | record age | Art. 6(1)(f) | scheduled daily in `ObservabilityServiceProvider`, on; Horizon trims its own copy after 7 days |
| Telescope, Pulse | none | Operational telemetry | Telescope 48 hours (dev only); Pulse own trim | window | Art. 6(1)(f) | window, not a rule; decision still open (#17) |
| Accounts that never confirmed their address | `identity:purge-unconfirmed-accounts` | Remove bot sign-ups that hold nothing | 7 days after sign-up | sign-up | Art. 5(1)(c), (e) GDPR; D-BOT-05 | own job, **off** until `IDENTITY_UNCONFIRMED_CLEANUP_ENABLED=true` |
| Dormant accounts (confirmed, no activity) | none | | | | | **not built, see open questions** |

## Invoice release

`ReleaseArchivedDocuments` deletes the archived PDF of an invoice or credit note, never earlier than ten years from the end of the calendar year of issue (issued in 2026: kept to 2036-12-31, released from 2037-01-01), whatever period a rule names; a longer rule holds it back further. It needs the rule **and** `COMMERCE_INVOICE_RELEASE_ENABLED=true`. The row, number, amounts and `document_sha256` stay; `document_released_at` is stamped; each release is audited (`commerce.invoice-document.released`: number, issue date, sha256, no personal data). The first document can be released on 2037-01-01, so this is not urgent.

## Accounts that never confirmed their address (#771, D-BOT-05)

Since 2026-11-09 bots sign up every hour or two with random names and never confirm. An account whose address is **not confirmed 7 days after sign-up** and that **holds nothing** is removed through the normal subject deletion: a deletion request in `anonymize` mode is opened for it, so every module's own erasure runs, and the account becomes the usual tombstone ("Deleted account", address freed). Never a raw delete. Identity decides who qualifies and raises `UnconfirmedAccountExpired`; Compliance opens the request (recorded with `opened_by_rule`) and sends **no** acknowledgement mail, because the address was never confirmed and may be a stranger's. Each removal is audited as `identity.account.unconfirmed-purged` (rule `unconfirmed-account-cleanup`, the age and the request id) beside the `compliance.deletion.dispatched` entry of the request itself.

**It ships off.** Nothing is deleted until the operator sets `IDENTITY_UNCONFIRMED_CLEANUP_ENABLED=true`; while it is off the command only reports.

| Setting | Default | Meaning |
|---|---|---|
| `IDENTITY_UNCONFIRMED_CLEANUP_ENABLED` | `false` | The switch. Off: the daily run does nothing and the command is a dry run. |
| `IDENTITY_UNCONFIRMED_CLEANUP_DAYS` | `7` | Minimum age in days (at least 1). |
| `IDENTITY_UNCONFIRMED_CLEANUP_MAX_PER_RUN` | `200` | Most accounts one run removes; the rest wait for the next night. |

Operations:

```
php artisan identity:purge-unconfirmed-accounts --dry-run          # counts and reasons; deletes nothing, with the switch on or off
php artisan identity:purge-unconfirmed-accounts --dry-run --ids    # plus the account ids (no names, no addresses)
php artisan identity:purge-unconfirmed-accounts --dry-run --ids --why   # plus the reason codes of every account that stays
php artisan identity:purge-unconfirmed-accounts --days=14 --limit=20   # a deliberate run (needs the switch on)
```

1. Run the dry run on production and read the counts: how many are old and never confirmed, how many would go, and why the others stay.
2. Switch it on (Helm value, then redeploy). The scheduler runs it daily at 04:10; the run is also the place to look when a person says their account vanished (the audit entry names the rule).
3. Switch it off the same way. Accounts already deleted stay deleted; the tombstone keeps the account id so no other module's reference breaks.

A candidate is an active account that was never merged, never had an address confirmed (neither now nor before an address change) and is older than the setting. It **stays** when it holds anything:

- **Identity:** a second brand membership or a profile or banner image; a linked sign-in (Steam, Discord, console OIDC); a passkey; two-factor; a role, permission or console role grant; a live session or a "remember me" token; anything chosen on the profile (tagline, status, links, language, time zone, visibility, attendee-list or seat-name opt-in, notification or shortcut preference).
- **Every other module**, read through its data-export handler (so no foreign table is read, ADR-0004): orders, carts, coupons and redemptions (Commerce); registrations, waiting-list entries, entry-condition declarations (Registration); admissions, claim links, presence and check-ins (Admission); competition teams, entries, results, linked game accounts (Competition); resource claims, bookings, plans, seat opt-ins (Resources); crew assignments and the crew list (Staffing); support requests and replies (Support); community messages, mutes, connections, event participations (Community); comments, reactions and reports (Platform); API tokens and MCP grants (Extensibility); player accounts and match sessions (Game Ops); subject requests (Compliance); notification preferences, notice groups and acknowledgements, and any mail that is not one of the account's own `identity.*` mails (Messaging); hub access and theme choices (Platform).
- What a fresh sign-up holds by itself does not count: the profile projections in Community, Content, Staffing and Messaging, the plain Community membership every account gets on a brand with Community on (one with an avatar, a banner or a hidden profile still counts), the verification mail and its bounces, the signed agreement to the brand's required policies. The test registers the real account with Community on, as production runs it (the first production dry run, 2026-11-11, kept every bot because of the membership).
- A module that cannot answer keeps the account too. A module that starts to hold something new keeps its accounts out of the cleanup automatically (a test registers a real account and fails if the baseline grows).

Not covered: rows keyed only by an e-mail address and not by the account (a bounce, a suppression). They are not a reason to keep a never-confirmed account, and the normal deletion handles them as it does for anyone.

## Open questions for the operator (not decided in code)

1. **Invoice release, what may go.** Only the PDF is released. May the billing-party snapshot on the invoice row (name, address) and the order's payer link be erased too, and is the row itself a book entry that stays? Until answered the row stays.
2. **Ten or eight years.** The repo says ten (ADR-0031); since 2025 the law has eight for Buchungsbelege. The code keeps ten, the conservative reading. Confirm with the tax advisor.
3. **Ablaufhemmung (§147 Abs. 3 AO).** The period does not run out while an audit or the assessment period is open. The code cannot know that. Does the operator want a manual hold before the switch goes on?
4. **Dormant accounts** (confirmed, then no activity; the never-confirmed case is built, above). Nothing records a last login or last activity, so "dormant" has no clock, and deleting an account means the full subject-deletion fan-out across modules (anonymise, never erase, where invoices exist). Which signals count as activity, after how long, and with a warning mail first? Adding a login timestamp touches the login path and was left out before SX31.
5. **Check-ins and the `event_attended` coupon.** `AdmissionEventAttendance` answers "was there" from check-ins. Deleting an event's check-ins means nobody counts as having attended it. Choose the check-in period with that in mind, or decide how attendance for coupons is kept (a count or flag instead of scans).
6. **Rejected scans of an unknown code** have no admission and so no event; the category does not cover them.
7. **Telescope and Pulse** still have a window and no rule (#17).
