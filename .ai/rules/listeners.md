---
paths:
  - 'app-modules/*/src/Listeners/**'
---

# Listeners

## Listeners register explicitly; modular event discovery is off
Register every listener with Event::listen in the module's own ServiceProvider (ADR-0003). InterNACHI modular's event discovery is disabled (`config/app-modules.php` → `should_discover_events => false`): it scans the same `src/Listeners/` directories and would register everything a second time, so each listener ran TWICE per event. Idempotent projections masked this for months; Messaging's send listeners surfaced it as duplicate mail. Do not re-enable discovery, and do not rely on it as registration — a listener without an Event::listen line never fires.

## A listener resolves scoped bindings at call time, never in its constructor
The event dispatcher is a boot-time singleton that builds listener classes with the container it was constructed with. Under Octane that is the worker's base application, while every request runs in a cloned sandbox whose scoped instances (`BrandContext`, `OperatorContext`) are the ones the middleware filled — so a listener that constructor-injects `BrandContext` reads an empty context on every Octane request and silently does nothing. Tests never notice: there both containers are the same object. `RecordBrandMembership` did exactly this for three weeks and no membership was ever written on the dev cluster (#142). Call `app(BrandContext::class)` inside `handle()` instead, and reproduce the bug in a test by building the listener from `clone app()` after `app()->forgetScopedInstances()` while the brand is set on the current application only (`BrandMembershipTest`).

## A listener on an event fired inside a money or door transaction decides whether it may roll that transaction back (#718)
`OrderPaid`, `PaymentReceived` and `PaymentUnapplied` (`RecordPaymentSuccess`) and `AdmissionCheckedIn` and `CheckInRejected` (`RecordCheckIn`) are dispatched inside the payment's or the scan's transaction, and a synchronous listener's exception rolls the whole thing back. Keep a listener synchronous only when the state is wrong or a promise broken without it: the Rechnung of a paid order (ADR-0048), the pickup code, the registration's confirmation, a coupon's spend, Commerce's refund-block read model (ADR-0037). Everything that tells or records follows the commit: a mail, notice or projection is `ShouldQueue` with `$afterCommit = true`, `$tries` and a `failed()` that logs at error level (a failed after-commit listener has no webhook retry behind it, the queue is the retry); a metric recorder uses `RecordsAfterCommit`, which also reports its own failure. A door must never fail a scan over a listener: the client reads a failed scan as a refusal (ADR-0033). Do not rely on listener registration order; a listener that needs another's write is queued after the commit and reads it from the database.
