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
| Dormant accounts | none | | | | | **not built, see open questions** |

## Invoice release

`ReleaseArchivedDocuments` deletes the archived PDF of an invoice or credit note, never earlier than ten years from the end of the calendar year of issue (issued in 2026: kept to 2036-12-31, released from 2037-01-01), whatever period a rule names; a longer rule holds it back further. It needs the rule **and** `COMMERCE_INVOICE_RELEASE_ENABLED=true`. The row, number, amounts and `document_sha256` stay; `document_released_at` is stamped; each release is audited (`commerce.invoice-document.released`: number, issue date, sha256, no personal data). The first document can be released on 2037-01-01, so this is not urgent.

## Open questions for the operator (not decided in code)

1. **Invoice release, what may go.** Only the PDF is released. May the billing-party snapshot on the invoice row (name, address) and the order's payer link be erased too, and is the row itself a book entry that stays? Until answered the row stays.
2. **Ten or eight years.** The repo says ten (ADR-0031); since 2025 the law has eight for Buchungsbelege. The code keeps ten, the conservative reading. Confirm with the tax advisor.
3. **Ablaufhemmung (§147 Abs. 3 AO).** The period does not run out while an audit or the assessment period is open. The code cannot know that. Does the operator want a manual hold before the switch goes on?
4. **Dormant accounts.** Nothing records a last login or last activity, so "dormant" has no clock, and deleting an account means the full subject-deletion fan-out across modules (anonymise, never erase, where invoices exist). Which signals count as activity, after how long, and with a warning mail first? Adding a login timestamp touches the login path and was left out before SX31.
5. **Check-ins and the `event_attended` coupon.** `AdmissionEventAttendance` answers "was there" from check-ins. Deleting an event's check-ins means nobody counts as having attended it. Choose the check-in period with that in mind, or decide how attendance for coupons is kept (a count or flag instead of scans).
6. **Rejected scans of an unknown code** have no admission and so no event; the category does not cover them.
7. **Telescope and Pulse** still have a window and no rule (#17).
