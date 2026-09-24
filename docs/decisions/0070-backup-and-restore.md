# ADR-0070: The backup and restore targets, and the accepted bucket risk

**Status:** accepted (2026-09-24, decision for #167)

## Context

Three things carry state today, and only one of them is actually backed up.

**The database** is CNPG-managed
(`fleet-workloads/apps/konventix/database.yaml`). The `konventix-db`
`ObjectStore` points WAL archiving and base backups at
`s3://cnpg-backups` (Garage, `garage-s3.garage.svc.cluster.local:3900`),
`retentionPolicy: 30d`; the `konventix-db` `Cluster` archives WAL
continuously through the `barman-cloud.cloudnative-pg.io` plugin
(`isWALArchiver: true`); a `ScheduledBackup` named `konventix-db-daily`
takes one base backup a day at `0 30 3 * * *` (03:30). Together that is a
point-in-time-recoverable database: any moment inside the 30-day retention
window is reachable from the last base backup plus the WAL since.
`KonventixDatabaseBackupMissing` and `KonventixWalArchivingFailing`
(`docs/operations.md`) alert when either half stops working.

**Valkey** runs with `appendonly yes` (AOF) — confirmed in
`fleet-workloads/apps/konventix-valkey/fleet.yaml` and
`konventix-helm/docs/prerequisites.md:32`. It holds sessions, the queue and
the waiting room (D2, `konventix-helm/docs/prerequisites.md`): all of it is
either reconstructible from the database or, worst case, a dropped
in-flight job a queue retry or an operator replay recovers — nothing here
is a system of record. AOF durability is a bonus, not a requirement this
ADR sets a target for.

**The Garage buckets** (`invoices`, `media`, and `exports` once it exists —
ADR-0043) hold GoBD-archived invoice and credit-note documents and the
media library. Garage today gives them **replication only**: no second
copy outside Garage's own redundancy, no CNPG-style base-backup-plus-WAL
equivalent, nothing `KonventixDatabaseBackupMissing`'s alert family
watches. Operator decision, 2026-09-24: **Garage replication suffices for
now** — a second, independent copy of these buckets is real work (#167's
own scope note) and stays open, tracked in Hypercare, rather than blocking
this decision.

**OpenBao**, reached through ESO, holds `APP_KEY` (`konventix-app`
`ExternalSecret`, ADR-0049 point 12) and the PSP, mail and Reverb secrets.
It is deployment infrastructure with its own backup story outside this
repository's scope — a restore assumes it is already up, the same way it
assumes the cluster itself is.

## Decision

**RPO 5 minutes, RTO 60 minutes, for the database.** The 5-minute recovery
point objective holds while WAL archiving is actually working (CNPG's
`archive_timeout`); a failure is only detected once archiving has been
broken for fifteen minutes (`KonventixWalArchivingFailing`, severity
warning), and the RPO is degraded for however long it stays broken before
someone reacts. A PITR restore into a fresh recovery cluster built from the
object store, a chart install and a smoke test are sized to fit inside 60
minutes end to end (`docs/restore.md` is that sequence, in order, with the
commands). Neither number is a promise about the buckets or about Valkey —
see below.

**Accepted risk: the invoice and media buckets have no independent backup,
only Garage's own replication, until the Hypercare bucket-copy item lands.**
The GoBD exposure this leaves open, plainly: an issued invoice or credit
note document is a statutory record with a ten-year retention obligation
(§147 AO, `ReportInvoiceRetention`'s own docblock) and must survive
unaltered — Garage replication protects against a single node failing, not
against a bug, an operator mistake, or a Garage-level fault that touches
every replica at once. Until the second copy exists, that class of event
is unrecoverable data loss for a document the operator is legally required
to still produce ten years from now. This is accepted, not mitigated,
because the second copy is real implementation work #167 deliberately
scoped out of this task, and an accepted risk that is written down is safer
than an unaudited one.

**The restore order** (`docs/restore.md` has the commands): secrets first
(nothing else can run without `APP_KEY`), then the database (PITR from the
object store), then the buckets (Garage's own responsibility if they are
not already intact — this deployment does not restore them), then the
application (chart install with the install hook disabled, against the
already-recovered database), then migrations, then
`commerce:verify-invoice-documents` as the reconciliation step, then a
smoke pass.

**`commerce:verify-invoice-documents` is the reconciliation step after any
restore**, not a routine sweep — it is what turns "the database came back"
into "the database and the documents it points at came back together". A
database PITR'd to a moment the bucket's replication had not yet caught up
to, or a restore that recovers the database but not the buckets at all,
both look identical from the application's side until this command is run:
every `Invoice`/`CreditNote` row with a `document_path` is checked against
the `invoices` disk, and a mismatch in either direction — a row pointing at
a file that is not there, or a file no row references — is reported, never
silently repaired (an invoice's archived document is immutable, ADR-0031;
this command only ever asks a question).

**A restore rehearsal is an operator calendar item, quarterly, the first
one before the sale.** Rehearsing on staging is out of this task's scope
(operator-run); `docs/restore.md`'s "Rehearsals" heading holds the table
that each rehearsal fills in — date, duration, findings — so the runbook
accumulates evidence instead of staying a document nobody has tried against
a real recovery. The CNPG recovery manifest that `docs/restore.md` step 2
gives has not been applied to a live cluster yet; that first rehearsal is
what validates it before the runbook is trusted as written.

## Consequences

A restore has a written order and commands to follow instead of being
improvised at 3 a.m. from the CNPG and CloudNativePG docs. The RPO/RTO
numbers are targets the alerting already watches (`KonventixWalArchivingFailing`
for RPO, the runbook's own steps for RTO), not new instrumentation.

The bucket risk is now a named, dated decision rather than a silent gap:
anyone reading this ADR knows exactly what is and is not protected, and the
Hypercare backlog carries the item that closes it. Until it does, a Garage
incident that loses more than replication can absorb is a real, accepted
possibility for GoBD-archived documents — the operator has chosen this
knowingly rather than by omission.

`commerce:verify-invoice-documents` earns its keep beyond a restore too: it
is a cheap, on-demand check an operator can run any time the database and
the bucket are suspected to have drifted apart, with no schedule of its own
imposed by this decision.

Nothing here changes Valkey's operational posture — AOF was already on,
and this ADR does not ask for more than that, because nothing durable
lives there.
