# Restoring Konventix

The order to follow when the database, or the cluster it lives in, has to
come back from backup (#167, ADR-0070: RPO 5 minutes, RTO 60 minutes for
the database). Each step names the command; do them in order, because a
later step assumes an earlier one actually finished — the chart install in
step 4 against a database that has not finished PITR in step 2 fails in
confusing ways, not obvious ones.

This assumes the cluster itself, OpenBao, and Garage are already up. It
does not restore any of those.

## 1. Confirm secrets

Nothing below runs without `APP_KEY` (ADR-0049 point 12) — check OpenBao
is reachable and ESO is actually syncing before touching the database.

```
kubectl -n konventix get clustersecretstore openbao-konventix
kubectl -n konventix get externalsecret konventix-app
kubectl -n konventix get secret konventix-app -o jsonpath='{.data.APP_KEY}' | base64 -d | wc -c
```

The `ClusterSecretStore` should report `Ready`/`Valid`, the `ExternalSecret`
`SecretSynced`, and the last command a non-zero byte count — an empty
result means the secret exists but ESO has not actually written `APP_KEY`
into it yet.

## 2. Recover the database with PITR

The live cluster is `fleet-workloads/apps/konventix/database.yaml`: an
`ObjectStore` named **`konventix-db`** pointing the `barman-cloud.cloudnative-pg.io`
plugin at `s3://cnpg-backups` on Garage, with `retentionPolicy: 30d`, fed by
a daily `03:30` `ScheduledBackup` plus continuous WAL archiving. A recovery
cluster bootstraps from that same object store, naming the moment to
recover to:

```yaml
apiVersion: postgresql.cnpg.io/v1
kind: Cluster
metadata:
  name: konventix-db-restored
  namespace: konventix
spec:
  instances: 1
  imageName: ghcr.io/cloudnative-pg/postgresql:18.6-minimal-trixie # the live cluster's own
  storage:
    size: 10Gi # at least the live cluster's
    storageClass: ceph-rbd-retain
  bootstrap:
    recovery:
      source: konventix-db-backup
      recoveryTarget:
        targetTime: "2026-09-24 02:00:00+00" # the moment to recover to
  externalClusters:
    - name: konventix-db-backup
      plugin:
        name: barman-cloud.cloudnative-pg.io
        parameters:
          barmanObjectName: konventix-db # the ObjectStore above, by name
          serverName: <the live cluster's serverName> # see below
  plugins: # a real recovery only: leave this block out in a rehearsal
    - name: barman-cloud.cloudnative-pg.io
      isWALArchiver: true
      parameters:
        barmanObjectName: konventix-db
        serverName: konventix-db-restored # a new one, never the live cluster's
```

Read the values from the live cluster instead of trusting this page, because a
wrong `serverName` finds no backups, and instances differ (staging's ends in
`-r3`):

```
kubectl -n konventix get cluster konventix-db -o jsonpath='{.spec.imageName} {.spec.storage.size} {.spec.plugins[0].parameters.serverName}{"\n"}'
```

Leave out `recoveryTarget` to recover to the newest WAL. In a rehearsal also
leave out `plugins`, so the side cluster archives nothing, and set
`enablePDB: false`, so it can't block a node drain. Its volume is retained: to
remove a rehearsal, set the volume's reclaim policy to `Delete` first, or a
full copy of the data stays in Ceph.

**A web pod can't reach the recovered database by environment.** The config is
cached, so `env DB_HOST=konventix-db-restored-rw php artisan …` still talks to
the **live** database. To run a command against the recovered one without
moving the application, switch inside the process and check first:

```
kubectl -n konventix exec deploy/konventix-web -c web -- php artisan tinker --execute '
config(["database.connections.pgsql.host" => "konventix-db-restored-rw"]); DB::purge("pgsql");
$c = DB::selectOne("select current_setting(\x27cluster_name\x27) c")->c; echo "cluster=", $c, PHP_EOL;
if ($c !== "konventix-db-restored") { echo "ABORT", PHP_EOL; return; }
echo Artisan::call("commerce:verify-invoice-documents"), PHP_EOL, Artisan::output();'
```

Apply it, then watch it come up:

```
kubectl -n konventix apply -f konventix-db-restored.yaml
kubectl -n konventix get cluster konventix-db-restored -w
```

Do not point the application at it yet — step 4 does that deliberately,
once recovery has actually finished (`kubectl -n konventix get cluster
konventix-db-restored` reports `Cluster in healthy state`).

## 3. Buckets

Garage still holds `invoices`, `media` and (once built) `exports` — nothing
in this repository backs them up beyond Garage's own replication (ADR-0070:
accepted risk, tracked in Hypercare). If Garage itself needs restoring, that
is the platform's `garage` responsibility, not a step this application
performs — there is no bucket-restore command here because there is nothing
here that could run one.

## 4. Chart install against the recovered database

The live release is owned by Fleet, not run by hand: it is a `HelmOp`
(`fleet-workloads/apps/konventix-app/helmop.yaml`, inline values), and a
manual `helm upgrade --install` here would only win until Fleet's next
reconcile, which reads the bundle's own values and reverts
`database.existingSecret` straight back. Point the chart at the recovered
cluster's own connection secret (`konventix-db-restored-app`, the
CNPG-generated equivalent of the live cluster's) by editing the `HelmOp`
in `fleet-workloads` — set `database.existingSecret:
konventix-db-restored-app` and `install.enabled: false` there — the
post-install bootstrap hook must stay off, because the database already
has an operator, a first brand and their data, and `konventix:install`
would either find them and no-op or, worse, be run against the wrong
target by mistake. If the values change cannot land immediately, pause the
bundle first (Fleet's `Bundle`/`HelmOp` `spec.paused: true`) so a manual
`helm upgrade` survives long enough to verify, then land the values change
and unpause before leaving this rehearsal.

## 5. Migrate

The chart's own pre-upgrade hook runs `konventix:migrate` already
(ADR-0049 point 3), but confirm it explicitly against the recovered
database rather than trust a hook that may not have targeted it yet:

```
kubectl -n konventix exec deploy/konventix-web -- php artisan konventix:migrate
```

## 6. Erase again the people who were erased

A backup holds people who have been erased since it was taken (monthly
backups are kept four months, yearly ones two years, `config/backup.php`),
so a restore brings them back with name, address and handle. The fulfilled
deletion requests are the record of what was promised; re-run them:

```
kubectl -n konventix exec deploy/konventix-web -- php artisan compliance:reapply-deletions --since=2026-09-01 --dry-run
kubectl -n konventix exec deploy/konventix-web -- php artisan compliance:reapply-deletions --since=2026-09-01
```

`--since` is the date of the oldest backup that fed the restored database; a
too-early date only costs time, because every handler is idempotent. The
command calls the same module handlers as the original deletion and nothing
else: it leaves the requests, their per-module responses and `closed_at`
untouched, fires no `UserDeletionCompleted` and sends no mail. A failing
module is printed and the command exits non-zero; run it again once fixed.

The requests have to be newer than the data. A database restored as a whole
only knows the requests of its own moment, so a deletion fulfilled after the
backup is not in it at all. Before the old database is discarded, copy its
`data_subject_requests` rows closed after the backup into the restored one
(for example `pg_dump --data-only --inserts --on-conflict-do-nothing -t
data_subject_requests` from the old database, loaded with `psql` into the
restored one), or, if the old database is gone, file those requests again from
the mails and tickets that opened them. Run the command last, after step 5.
This step has not been rehearsed yet; the first restore rehearsal should try it.

## 7. Verify the invoice and credit-note archive

```
kubectl -n konventix exec deploy/konventix-web -- php artisan commerce:verify-invoice-documents
```

This is the reconciliation step (ADR-0070): it proves — or disproves — that
every archived invoice and credit note the recovered database points at is
actually still on the recovered (or still-intact) bucket. A non-zero exit
means the database and the bucket did not come back to the same moment;
read the missing-document lines it prints before doing anything else.

## 8. Smoke test

- `GET /up` answers 200.
- A brand's public home page loads.
- An admin login succeeds on the operator admin host.
- One invoice download (`/my/orders` → an invoice → download, or the
  admin console's own invoice document link) returns the PDF.

## Rehearsals

A restore rehearsal is a quarterly operator calendar item, the first one
before the sale (ADR-0070). This table is the record — one row per
rehearsal, filled in as it happens, not written ahead of time.

| Date | Duration | Findings |
| --- | --- | --- |
| 2026-11-06 | 2 min 41 s to healthy, 113 MB, staging, database only | Side cluster without WAL archiving; the application never pointed at it, so steps 4 and 5 are unrehearsed, and so is step 6. Newest data about 1 minute before the start. 250 of 257 tables identical, the rest had moved on since. Invoices: 103 checked, 0 missing, 182 orphan files from demo reseeds. It found this page's manifest out of date (image, size, `serverName`) and the cached-config trap, both fixed above. Production not rehearsed yet. |
